<?php

namespace App\Services;

use App\Models\Cantiere;
use App\Models\PianoSicurezza;
use App\Models\RevisionePiano;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * L'immagine dell'area del cantiere — foto aerea, mappa, stralcio della CTR —
 * che il PSC e il fascicolo stampano nell'anagrafica, sotto l'indirizzo.
 *
 * ## Una per cantiere
 *
 * L'area è la stessa per tutti e due i documenti, quindi l'immagine sta sul
 * **cantiere** (`cantieri.inquadramento`) e si carica una volta sola, dalla
 * scheda dei dati del cantiere. Prima ogni piano aveva la sua, e chi
 * scriveva PSC e fascicolo la caricava due volte — con il rischio di
 * aggiornarne una e dimenticare l'altra.
 *
 * ## Dove sta
 *
 * Sul disco `public`, in una cartella del cantiere (`inquadramenti/{id}`), e
 * sul cantiere solo il percorso e la didascalia. Ogni caricamento ha un nome
 * nuovo: non si sovrascrive mai un file.
 *
 * ## Perché i vecchi file non si cancellano subito
 *
 * Una revisione emessa congela i blocchi del documento, e il blocco
 * dell'immagine porta il percorso del file. Se sostituendo l'immagine si
 * cancellasse la vecchia, la revisione 0 si riscaricherebbe senza la mappa con
 * cui è stata consegnata. Quindi un file resta finché lo cita il cantiere o
 * una revisione di uno dei suoi piani, e `pulisci()` toglie gli altri: dopo
 * una sostituzione, una rimozione, l'eliminazione di una revisione.
 *
 * Le revisioni emesse quando l'immagine era del piano citano file nella
 * cartella di quel piano (`piani-sicurezza/{id}`): restano lì, e `pulisci()`
 * guarda anche quelle cartelle.
 *
 * Il cantiere eliminato si porta via tutte le cartelle (vedi
 * EliminazioneCantiere), il piano eliminato la sua.
 */
class InquadramentoArea
{
    public static function cartella(Cantiere|int $cantiere): string
    {
        return 'inquadramenti/'.($cantiere instanceof Cantiere ? $cantiere->id : $cantiere);
    }

    /** La cartella dove stavano le immagini quando erano del singolo piano. */
    public static function cartellaPiano(PianoSicurezza|int $piano): string
    {
        return 'piani-sicurezza/'.($piano instanceof PianoSicurezza ? $piano->id : $piano);
    }

    /** Salva l'immagine nuova al posto di quella che c'era. */
    public function salva(Cantiere $cantiere, UploadedFile $file, ?string $didascalia): void
    {
        // Ridotta come le foto (2560 pixel sul lato lungo): una mappa resta
        // leggibile a pagina intera, e il PDF non pesa decine di megabyte.
        $file = app(AlleggerimentoFoto::class)->alleggerisci($file);
        $estensione = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'jpg');
        $percorso = $file->storeAs(self::cartella($cantiere), Str::uuid()->toString().'.'.$estensione, 'public');

        $cantiere->inquadramento = [
            'percorso' => $percorso,
            'didascalia' => $this->didascalia($didascalia),
            'nome' => Str::limit($file->getClientOriginalName(), 200, ''),
        ];
        $cantiere->save();

        $this->pulisci($cantiere);
    }

    public function cambiaDidascalia(Cantiere $cantiere, ?string $didascalia): void
    {
        $inquadramento = $cantiere->inquadramento;
        if (! $inquadramento) {
            return;
        }
        $inquadramento['didascalia'] = $this->didascalia($didascalia);
        $cantiere->inquadramento = $inquadramento;
        $cantiere->save();
    }

    public function togli(Cantiere $cantiere): void
    {
        $cantiere->inquadramento = null;
        $cantiere->save();

        $this->pulisci($cantiere);
    }

    /**
     * Toglie dalle cartelle del cantiere e dei suoi piani i file che né il
     * cantiere né una revisione citano.
     */
    public function pulisci(Cantiere $cantiere): void
    {
        $disco = Storage::disk('public');
        $vivi = [];

        if ($attuale = $cantiere->inquadramento['percorso'] ?? null) {
            $vivi[basename($attuale)] = true;
        }

        $piani = $cantiere->pianiSicurezza()->pluck('id');
        $cartelle = [self::cartella($cantiere), ...$piani->map(fn ($id) => self::cartellaPiano($id))->all()];

        foreach ($cartelle as $cartella) {
            foreach ($disco->files($cartella) as $file) {
                $nome = basename($file);
                if (isset($vivi[$nome])) {
                    continue;
                }

                // Il nome è un uuid: cercarlo nel contenuto congelato basta, e
                // evita di decodificare ogni revisione (dove poi la «/» del
                // percorso è scritta «\/»).
                $citato = RevisionePiano::query()
                    ->whereIn('piano_sicurezza_id', $piani)
                    ->where('contenuto', 'like', '%'.$nome.'%')
                    ->exists();

                if (! $citato) {
                    $disco->delete($file);
                }
            }
        }
    }

    /** Il file come data URI, per il PDF; null se è sparito dal disco. */
    public static function dataUri(string $percorso): ?string
    {
        $disco = Storage::disk('public');
        if (! $disco->exists($percorso)) {
            return null;
        }

        $tipo = $disco->mimeType($percorso) ?: 'image/jpeg';

        return 'data:'.$tipo.';base64,'.base64_encode($disco->get($percorso));
    }

    private function didascalia(?string $testo): ?string
    {
        $testo = trim((string) $testo);

        return $testo === '' ? null : Str::limit($testo, 500, '');
    }
}
