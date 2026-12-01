<?php

namespace App\Services;

use App\Models\RevisionePiano;
use App\Models\Tecnico;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Timbro e firma di un tecnico, in un unico PNG: il PSC lo stampa nella
 * tabella delle firme dell'ultima pagina, nella riga del CSP e in quella del
 * CSE, al posto della casella vuota «Data e firma».
 *
 * ## Sta sul tecnico
 *
 * Timbro e firma sono della persona: chi fa il coordinatore su dieci cantieri
 * li carica una volta, nella sua scheda dell'anagrafica, e tutti i PSC in cui
 * è CSP o CSE li stampano. All'inizio stavano sul singolo piano, e andavano
 * ricaricati in ogni cantiere.
 *
 * Un PNG e non un JPEG: lo sfondo trasparente lascia vedere le righe della
 * tabella. Non si ricomprime come le foto: è piccolo, e si sporcherebbe.
 *
 * ## Dove sta, e quando si cancella
 *
 * In una cartella sola (`timbri/`), con un nome nuovo a ogni caricamento: non
 * si sovrascrive mai un file. Sul tecnico solo il percorso.
 *
 * Una revisione emessa congela i blocchi del documento, e il blocco delle
 * firme porta il percorso del PNG (vedi ComposizionePiano::firme). Sostituire
 * il timbro non deve cambiare un PSC già consegnato, quindi un file resta
 * finché lo cita un tecnico o una revisione, di qualunque cantiere. `pulisci()`
 * controlla solo i file che gli si passano — quello appena sostituito, quelli
 * citati da una revisione o da un cantiere che se ne va, quello di un tecnico
 * eliminato — invece di passare tutta la cartella a ogni giro.
 *
 * La cartella non è per tecnico apposta: la copia di un tecnico in un altro
 * studio (vedi SpostamentoUtente) copia il file accanto all'originale, e un
 * tecnico eliminato non porta via con sé un file che una revisione cita ancora.
 */
class TimbroTecnico
{
    public const CARTELLA = 'timbri';

    public function salva(Tecnico $tecnico, UploadedFile $file): void
    {
        $vecchio = $tecnico->timbro_path;

        $tecnico->timbro_path = $file->storeAs(self::CARTELLA, Str::uuid()->toString().'.png', 'public');
        $tecnico->save();

        $this->pulisci([$vecchio]);
    }

    public function togli(Tecnico $tecnico): void
    {
        $vecchio = $tecnico->timbro_path;

        $tecnico->timbro_path = null;
        $tecnico->save();

        $this->pulisci([$vecchio]);
    }

    /**
     * Cancella i file fra questi che non cita più né un tecnico né una
     * revisione. Quelli fuori dalla cartella dei timbri non li tocca: le
     * revisioni emesse quando la firma era del piano citano file nella
     * cartella del piano, che se ne va con lui.
     *
     * @param  iterable<?string>  $percorsi
     */
    public function pulisci(iterable $percorsi): void
    {
        $disco = Storage::disk('public');

        foreach ($percorsi as $percorso) {
            if (! $percorso || ! str_starts_with($percorso, self::CARTELLA.'/')) {
                continue;
            }

            // Senza gli scope: un tecnico di un altro studio (la copia fatta
            // spostando un utente) può citare lo stesso file.
            $citato = DB::table('tecnici')->where('timbro_path', $percorso)->exists()
                // Il nome è un uuid: basta cercarlo nel contenuto congelato, dove
                // la «/» del percorso è scritta «\/».
                || RevisionePiano::query()->where('contenuto', 'like', '%'.basename($percorso).'%')->exists();

            if (! $citato) {
                $disco->delete($percorso);
            }
        }
    }

    /**
     * I PNG di timbro e firma che un documento composto cita: da passare a
     * `pulisci()` dopo aver eliminato la revisione o il cantiere che lo
     * conteneva.
     *
     * @return list<string>
     */
    public static function citatiDa(?array $documento): array
    {
        return collect($documento['blocchi'] ?? [])
            ->flatMap(fn ($blocco) => array_values($blocco['firme'] ?? []))
            ->filter()
            ->unique()
            ->values()
            ->all();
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
