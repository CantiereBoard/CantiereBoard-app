<?php

namespace App\Services;

use App\Models\PianoSicurezza;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Timbro e firma di CSP e CSE, che il PSC stampa nell'ultima pagina, nella
 * tabella delle firme, al posto della casella vuota «Data e firma».
 *
 * ## Un PNG per coordinatore, sul piano
 *
 * Timbro e firma stanno in un'unica immagine, di solito scansionata e
 * scontornata: un PNG, perché la trasparenza lascia vedere le righe della
 * tabella. Non si riduce come le foto: è piccola, e ricomprimerla la
 * sporcherebbe.
 *
 * Sta sul **piano** e non sul tecnico: una firma messa in un documento la
 * decide chi firma quel documento, e caricarla in un cantiere non deve farla
 * comparire nei PSC di tutti gli altri. Per lo stesso motivo la copia da un
 * altro cantiere non la porta con sé.
 *
 * ## Dove sta
 *
 * In `piani-sicurezza/{id}/firme`, sul disco `public`; sul piano solo il
 * percorso e il nome del file. Ogni caricamento ha un nome nuovo, e come per
 * l'inquadramento (vedi InquadramentoArea) un file resta finché lo cita il
 * piano o una delle sue revisioni emesse: la revisione 0 si riscarica con la
 * firma con cui è stata consegnata. La cartella è dentro quella del piano,
 * quindi la portano via l'eliminazione del piano e quella del cantiere.
 */
class FirmePiano
{
    /** I coordinatori che firmano con timbro, nell'ordine della tabella. */
    public const RUOLI = [
        'csp' => 'Coordinatore per la progettazione',
        'cse' => 'Coordinatore per l\'esecuzione',
    ];

    public static function cartella(PianoSicurezza|int $piano): string
    {
        return InquadramentoArea::cartellaPiano($piano).'/firme';
    }

    public function salva(PianoSicurezza $piano, string $ruolo, UploadedFile $file): void
    {
        $percorso = $file->storeAs(self::cartella($piano), Str::uuid()->toString().'.png', 'public');

        $firme = $piano->firme ?? [];
        $firme[$ruolo] = [
            'percorso' => $percorso,
            'nome' => Str::limit($file->getClientOriginalName(), 200, ''),
        ];
        $piano->firme = $firme;
        $piano->save();

        $this->pulisci($piano);
    }

    public function togli(PianoSicurezza $piano, string $ruolo): void
    {
        $firme = $piano->firme ?? [];
        unset($firme[$ruolo]);
        $piano->firme = $firme ?: null;
        $piano->save();

        $this->pulisci($piano);
    }

    /** Toglie dalla cartella i file che né il piano né una revisione citano. */
    public function pulisci(PianoSicurezza $piano): void
    {
        $disco = Storage::disk('public');
        $vivi = collect($piano->firme ?? [])->pluck('percorso')->filter()->map(fn ($p) => basename($p))->flip();

        foreach ($disco->files(self::cartella($piano)) as $file) {
            $nome = basename($file);
            if ($vivi->has($nome)) {
                continue;
            }

            // Il nome è un uuid: basta cercarlo nel contenuto congelato.
            $citato = $piano->revisioni()->getQuery()->where('contenuto', 'like', '%'.$nome.'%')->exists();
            if (! $citato) {
                $disco->delete($file);
            }
        }
    }

    /**
     * Come la vede l'interfaccia: per ruolo, nome del file e una versione da
     * mettere nell'indirizzo; null se manca.
     *
     * @return array<string, array{nome: ?string, versione: string}|null>
     */
    public static function descrizione(PianoSicurezza $piano): array
    {
        $firme = $piano->firme ?? [];

        return collect(self::RUOLI)->map(fn ($_, $ruolo) => empty($firme[$ruolo]['percorso']) ? null : [
            'nome' => $firme[$ruolo]['nome'] ?? null,
            'versione' => substr(md5($firme[$ruolo]['percorso']), 0, 12),
        ])->all();
    }

    /**
     * Le misure in millimetri con cui l'immagine entra in una casella di
     * `$larghezza` per `$altezza` senza deformarsi; null se il file non c'è
     * più o non è un'immagine.
     *
     * @return array{0: float, 1: float}|null
     */
    public static function misure(string $percorso, float $larghezza, float $altezza): ?array
    {
        $disco = Storage::disk('public');
        if (! $disco->exists($percorso) || ($dimensioni = @getimagesize($disco->path($percorso))) === false) {
            return null;
        }

        $scala = min($larghezza / $dimensioni[0], $altezza / $dimensioni[1]);

        return [round($dimensioni[0] * $scala, 1), round($dimensioni[1] * $scala, 1)];
    }
}
