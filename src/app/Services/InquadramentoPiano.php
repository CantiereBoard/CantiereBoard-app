<?php

namespace App\Services;

use App\Models\PianoSicurezza;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * L'immagine dell'area del cantiere — foto aerea, mappa, stralcio della CTR —
 * che il PSC e il fascicolo stampano nell'anagrafica, sotto l'indirizzo.
 *
 * ## Dove sta
 *
 * Sul disco `public`, in una cartella per piano (`piani-sicurezza/{id}`), e nel
 * piano solo il percorso e la didascalia, in `dati.inquadramento`. Ogni
 * caricamento ha un nome nuovo: non si sovrascrive mai un file.
 *
 * ## Perché i vecchi file non si cancellano subito
 *
 * Una revisione emessa congela i blocchi del documento, e il blocco
 * dell'immagine porta il percorso del file. Se sostituendo l'immagine si
 * cancellasse la vecchia, la revisione 0 si riscaricherebbe senza la mappa con
 * cui è stata consegnata. Quindi un file resta finché lo cita il piano o una
 * sua revisione, e `pulisci()` toglie gli altri: dopo una sostituzione, una
 * rimozione, l'eliminazione di una revisione.
 *
 * Il piano eliminato e il cantiere eliminato si portano via la cartella intera
 * (vedi EliminazioneCantiere).
 */
class InquadramentoPiano
{
    public static function cartella(PianoSicurezza|int $piano): string
    {
        return 'piani-sicurezza/'.($piano instanceof PianoSicurezza ? $piano->id : $piano);
    }

    /** Salva l'immagine nuova al posto di quella che c'era. */
    public function salva(PianoSicurezza $piano, UploadedFile $file, ?string $didascalia): void
    {
        // Ridotta come le foto (2560 pixel sul lato lungo): una mappa resta
        // leggibile a pagina intera, e il PDF non pesa decine di megabyte.
        $file = app(AlleggerimentoFoto::class)->alleggerisci($file);
        $estensione = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'jpg');
        $percorso = $file->storeAs(self::cartella($piano), Str::uuid()->toString().'.'.$estensione, 'public');

        $dati = $piano->dati ?? [];
        $dati['inquadramento'] = [
            'percorso' => $percorso,
            'didascalia' => $this->didascalia($didascalia),
            'nome' => Str::limit($file->getClientOriginalName(), 200, ''),
        ];
        $piano->dati = $dati;
        $piano->save();

        $this->pulisci($piano);
    }

    public function cambiaDidascalia(PianoSicurezza $piano, ?string $didascalia): void
    {
        $dati = $piano->dati ?? [];
        if (! isset($dati['inquadramento'])) {
            return;
        }
        $dati['inquadramento']['didascalia'] = $this->didascalia($didascalia);
        $piano->dati = $dati;
        $piano->save();
    }

    public function togli(PianoSicurezza $piano): void
    {
        $dati = $piano->dati ?? [];
        unset($dati['inquadramento']);
        $piano->dati = $dati;
        $piano->save();

        $this->pulisci($piano);
    }

    /** Toglie dalla cartella del piano i file che né il piano né una revisione citano. */
    public function pulisci(PianoSicurezza $piano): void
    {
        $disco = Storage::disk('public');
        $vivi = [];

        if ($attuale = $piano->dati['inquadramento']['percorso'] ?? null) {
            $vivi[basename($attuale)] = true;
        }

        foreach ($disco->files(self::cartella($piano)) as $file) {
            $nome = basename($file);
            if (isset($vivi[$nome])) {
                continue;
            }

            // Il nome è un uuid: cercarlo nel contenuto congelato basta, e
            // evita di decodificare ogni revisione (dove poi la «/» del
            // percorso è scritta «\/»).
            $citato = $piano->revisioni()->reorder()
                ->where('contenuto', 'like', '%'.$nome.'%')
                ->exists();

            if (! $citato) {
                $disco->delete($file);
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
