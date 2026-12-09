<?php

namespace App\Services;

use App\Models\Cantiere;
use App\Models\PuntoFoto;
use App\Models\RevisionePiano;
use Illuminate\Support\Facades\Storage;

/**
 * Elimina un cantiere e tutto quello che si porta dietro sul disco.
 *
 * Esiste per una ragione precisa: **le righe del database se ne vanno da sole,
 * i file no.** Ogni tabella figlia ha una foreign key con `cascadeOnDelete`, e
 * quella parte funziona senza che nessuno ci pensi; ma un `file_path` che
 * sparisce dal database lascia il file dov'era, per sempre. Un cantiere con
 * venti tavole e cinquanta foto se ne va lasciando settanta file che nessuno
 * saprà più a cosa appartenevano.
 *
 * Sta in un servizio e non dentro il controller perché è il posto dove
 * guardare quando si aggiunge una funzionalità che salva file: un elenco solo,
 * accanto a quello dell'esportazione (vedi EsportazioneCantiere), invece di una
 * riga persa in mezzo a un metodo che fa anche i controlli di permesso.
 *
 * Chi aggiunge un modulo che carica file aggiunge un metodo qui.
 *
 * Il PSC e il fascicolo (modulo psc) hanno solo l'immagine dell'area
 * nell'anagrafica: le revisioni emesse non sono file ma righe — il documento
 * congelato sta in `revisioni_piano.contenuto` e il PDF si rifà da lì — e se ne
 * vanno con il cantiere per cascata come le voci.
 */
class EliminazioneCantiere
{
    public function elimina(Cantiere $cantiere): void
    {
        $this->fileDeiDocumenti($cantiere);
        $this->fileDelleCoseDaFare($cantiere);
        $this->fileDelleNote($cantiere);
        $this->fileDeiDisegni($cantiere);
        $this->fileDeiVerbali($cantiere);
        $this->fileDeiPuntiFoto($cantiere);
        $this->fileDelleFotoDelCantiere($cantiere);
        // Le miniature della cronologia delle foto: derivati di tutto quello
        // che sta sopra, in una cartella del cantiere che se ne va intera.
        Storage::disk('public')->deleteDirectory(MiniatureFoto::cartella($cantiere->id));
        // La foto dell'elenco: una miniatura sola, ma un file come gli altri.
        $this->cancella($cantiere->foto_path);
        // L'immagine dell'area di PSC e fascicolo, con quelle sostituite che
        // le revisioni emesse tenevano in vita: la cartella del cantiere, e
        // quelle dei piani di quando l'immagine era di ciascun piano.
        Storage::disk('public')->deleteDirectory(InquadramentoArea::cartella($cantiere));
        foreach ($cantiere->pianiSicurezza()->pluck('id') as $piano) {
            Storage::disk('public')->deleteDirectory(InquadramentoArea::cartellaPiano($piano));
        }

        // I timbri dei coordinatori sono dei tecnici e restano; se ne vanno
        // solo quelli già sostituiti che le revisioni di questo cantiere
        // tenevano in vita (vedi TimbroTecnico).
        $timbri = RevisionePiano::query()
            ->whereIn('piano_sicurezza_id', $cantiere->pianiSicurezza()->select('id'))
            ->get(['contenuto'])
            ->flatMap(fn (RevisionePiano $r) => TimbroTecnico::citatiDa($r->contenuto))
            ->unique();

        $cantiere->delete();

        app(TimbroTecnico::class)->pulisci($timbri);
    }

    /**
     * I documenti **propri** del cantiere, record e file.
     *
     * Quelli di imprese e artigiani no, ed è deliberato: sono documenti
     * dell'anagrafica — una visura, un DURC — che valgono su ogni cantiere. La
     * foreign key su `documents.cantiere_id` è `null on delete`, quindi perdono
     * il riferimento a questo cantiere e restano legati a chi li porta.
     */
    private function fileDeiDocumenti(Cantiere $cantiere): void
    {
        foreach ($cantiere->documenti as $documento) {
            $this->cancella($documento->file_path);
            $documento->delete();
        }
    }

    /**
     * Le foto delle cose da fare e quelle dei commenti che le seguono nel tempo.
     *
     * Righe e file insieme: gli allegati sono polimorfi, senza una foreign key
     * che se li porti via quando il cantiere trascina con sé voci e commenti.
     */
    private function fileDelleCoseDaFare(Cantiere $cantiere): void
    {
        foreach ($cantiere->coseDaFare()->with('commenti')->get() as $cosa) {
            $cosa->eliminaAllegati();

            foreach ($cosa->commenti as $commento) {
                $commento->eliminaAllegati();
            }
        }
    }

    /** Foto, PDF e gli altri file attaccati alle note. Come sopra, righe comprese. */
    private function fileDelleNote(Cantiere $cantiere): void
    {
        foreach ($cantiere->note()->get() as $nota) {
            $nota->eliminaAllegati();
        }
    }

    /**
     * Ogni disegno ne lascia tre: l'originale caricato, il DXF derivato e la
     * miniatura che lo fa riconoscere nell'elenco. Più due per ogni versione
     * precedente: il suo originale e il suo derivato.
     *
     * Gli appunti presi sopra le tavole non compaiono qui perché non sono file:
     * stanno in `lucidi`, e la foreign key sul disegno se li porta via da sé.
     */
    private function fileDeiDisegni(Cantiere $cantiere): void
    {
        foreach ($cantiere->disegni as $disegno) {
            $this->cancella($disegno->file_path);
            $this->cancella($disegno->dxf_path);
            $this->cancella($disegno->miniatura_path);

            // E i due file di ogni versione precedente.
            foreach ($disegno->versioni as $versione) {
                $this->cancella($versione->file_path);
                $this->cancella($versione->dxf_path);
            }
        }
    }

    /**
     * Ogni foto di un verbale ne lascia due: l'originale caricato e la copia
     * rimpicciolita che finisce nel PDF.
     *
     * Le righe se ne vanno da sole con la foreign key sul verbale; i file no,
     * quelli li conosce solo PHP.
     */
    private function fileDeiVerbali(Cantiere $cantiere): void
    {
        foreach ($cantiere->verbali()->with('foto')->get() as $verbale) {
            foreach ($verbale->foto as $foto) {
                foreach ($foto->file() as $percorso) {
                    $this->cancella($percorso);
                }
            }
        }
    }

    /**
     * I punti sulle tavole (modulo fotografie): le loro foto, che sono
     * allegati, e il ritaglio della tavola che fa da anteprima. Le righe dei
     * punti se ne andrebbero con il cantiere per foreign key, ma senza passare
     * dal modello nessuno toglierebbe i file: si tolgono qui, col modello.
     */
    private function fileDeiPuntiFoto(Cantiere $cantiere): void
    {
        PuntoFoto::where('cantiere_id', $cantiere->id)->get()->each->delete();
    }

    /**
     * Le foto caricate dalla linguetta Foto, attaccate al cantiere e basta.
     * Il modello le toglierebbe anche da sé nel `deleting` (`HaAllegati`), ma
     * qui l'elenco dei file di un cantiere dev'essere completo da leggere.
     */
    private function fileDelleFotoDelCantiere(Cantiere $cantiere): void
    {
        $cantiere->eliminaAllegati();
    }

    /**
     * Un percorso vuoto non è un errore — la foto è facoltativa — e un file già
     * sparito nemmeno: qui si sta cancellando, e trovare il lavoro già fatto va
     * benissimo.
     */
    private function cancella(?string $percorso): void
    {
        if ($percorso) {
            Storage::disk('public')->delete($percorso);
        }
    }
}
