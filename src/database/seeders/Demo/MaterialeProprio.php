<?php

namespace Database\Seeders\Demo;

use Illuminate\Http\UploadedFile;

/**
 * Il materiale preparato a mano da chi gestisce la demo: disegni veri, foto
 * vere, appunti disegnati sopra.
 *
 * Sta in `database/seeders/Demo/materiale/`, fuori dal repository (vedi
 * .gitignore) e fuori dai file che il ripristino notturno cancella: ogni
 * notte il seeder lo ricarica da lì, passando dalle API come tutto il resto.
 * È il solo modo in cui un file entra nella demo, perché ai visitatori i
 * caricamenti sono chiusi (ProtezioneDemo).
 *
 * Cosa caricare e dove lo dice `materiale.json`, nella stessa cartella. Il
 * formato, con un esempio, è in docs/demo.md.
 *
 * **Un errore qui non ferma il ripristino.** Il resto del seeder, se fallisce,
 * lascia la demo in manutenzione, e va bene: è codice, e si rompe con un
 * rilascio che si vede. Questo invece è un file scritto a mano, e un nome
 * sbagliato non deve tenere la demo chiusa fino al mattino: la voce che non va
 * si salta e il perché finisce nel log. Prima di aspettare la notte lo si
 * controlla con `php artisan demo:materiale`.
 */
class MaterialeProprio
{
    /** I cantieri del seeder in cui si può mettere materiale, con la chiave da usare nel file. */
    public const CANTIERI = ['villa-aurora', 'palazzina', 'scuola'];

    private const FORMATI_DISEGNO = ['dwg', 'dxf', 'pdf'];

    private const FORMATI_FOTO = ['jpg', 'jpeg', 'png'];

    /** @var list<string> le copie date alle API, da togliere alla fine */
    private array $copie = [];

    public function __construct(private ?string $cartella = null)
    {
        $this->cartella ??= __DIR__.'/materiale';
    }

    public function cartella(): string
    {
        return $this->cartella;
    }

    public function presente(): bool
    {
        return is_file($this->cartella.'/materiale.json');
    }

    /**
     * Il contenuto di `materiale.json`, ripulito: solo le voci che si possono
     * caricare, ognuna con i suoi file già trovati. Quello che non va finisce
     * in `problemi`, con una frase che dice dove.
     *
     * @return array{cantieri: array<string, array{disegni: list<array>, foto: list<array>}>, problemi: list<string>}
     */
    public function leggi(): array
    {
        $problemi = [];
        $cantieri = [];

        if (! $this->presente()) {
            return ['cantieri' => [], 'problemi' => []];
        }

        $dati = json_decode((string) file_get_contents($this->cartella.'/materiale.json'), true);
        if (! is_array($dati)) {
            return ['cantieri' => [], 'problemi' => ['materiale.json non è un JSON valido: '.json_last_error_msg().'.']];
        }

        foreach ($dati as $chiave => $contenuto) {
            if (! in_array($chiave, self::CANTIERI, true)) {
                $problemi[] = "«{$chiave}» non è un cantiere della demo: si può usare ".implode(', ', self::CANTIERI).'.';

                continue;
            }

            $cantieri[$chiave] = ['disegni' => [], 'foto' => []];

            foreach ((array) ($contenuto['disegni'] ?? []) as $i => $disegno) {
                $dove = "{$chiave}, disegno ".($i + 1);
                $voce = $this->disegno((array) $disegno, $dove, $problemi);
                if ($voce !== null) {
                    $cantieri[$chiave]['disegni'][] = $voce;
                }
            }

            foreach ((array) ($contenuto['foto'] ?? []) as $i => $foto) {
                $voce = $this->foto($foto, "{$chiave}, foto ".($i + 1), $problemi);
                if ($voce !== null) {
                    $voce['giorni'] = $this->giorni($foto, "{$chiave}, foto ".($i + 1), $problemi);
                    $voce['etichette'] = $this->etichette($foto);
                    $cantieri[$chiave]['foto'][] = $voce;
                }
            }
        }

        return ['cantieri' => $cantieri, 'problemi' => $problemi];
    }

    /** Il file come lo vogliono le API. */
    public function file(string $percorso): UploadedFile
    {
        $estensione = strtolower(pathinfo($percorso, PATHINFO_EXTENSION));
        $mime = match ($estensione) {
            'pdf' => 'application/pdf',
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'dxf' => 'image/vnd.dxf',
            default => 'application/octet-stream',
        };

        // Una copia: chi riceve il caricamento lo sposta, e l'originale nella
        // cartella deve restare per la notte dopo.
        $copia = sys_get_temp_dir().'/cantiereboard-materiale-'.bin2hex(random_bytes(6)).'.'.$estensione;
        copy($percorso, $copia);
        $this->copie[] = $copia;

        return new UploadedFile($copia, basename($percorso), $mime, null, true);
    }

    public function pulisci(): void
    {
        foreach ($this->copie as $copia) {
            @unlink($copia);
        }
        $this->copie = [];
    }

    private function disegno(array $d, string $dove, array &$problemi): ?array
    {
        $file = $this->trova($d['file'] ?? null, self::FORMATI_DISEGNO, $dove, $problemi);
        if ($file === null) {
            return null;
        }

        $miniatura = null;
        if (! empty($d['miniatura'])) {
            $miniatura = $this->trova($d['miniatura'], ['png'], "{$dove}, miniatura", $problemi);
        }

        $punti = [];
        foreach ((array) ($d['punti'] ?? []) as $j => $p) {
            $p = (array) $p;
            $qui = "{$dove}, punto ".($j + 1);

            if (! is_numeric($p['x'] ?? null) || ! is_numeric($p['y'] ?? null)) {
                $problemi[] = "{$qui}: servono «x» e «y», le coordinate del disegno.";

                continue;
            }

            $foto = [];
            foreach ((array) ($p['foto'] ?? []) as $k => $f) {
                $voce = $this->foto($f, "{$qui}, foto ".($k + 1), $problemi);
                if ($voce !== null) {
                    $foto[] = $voce;
                }
            }

            $punti[] = [
                'x' => (float) $p['x'],
                'y' => (float) $p['y'],
                'titolo' => isset($p['titolo']) ? (string) $p['titolo'] : null,
                'giorni' => $this->giorni($p, $qui, $problemi),
                'etichette' => $this->etichette($p),
                'foto' => $foto,
            ];
        }

        return [
            'file' => $file,
            'nome' => isset($d['nome']) ? (string) $d['nome'] : pathinfo($file, PATHINFO_FILENAME),
            'descrizione' => isset($d['descrizione']) ? (string) $d['descrizione'] : null,
            'miniatura' => $miniatura,
            'punti' => $punti,
        ];
    }

    /**
     * Una foto: il solo nome del file, oppure un oggetto con `file` e, se ci
     * sono, gli `appunti` salvati dall'interfaccia.
     */
    private function foto(mixed $f, string $dove, array &$problemi): ?array
    {
        $f = is_string($f) ? ['file' => $f] : (array) $f;

        $file = $this->trova($f['file'] ?? null, self::FORMATI_FOTO, $dove, $problemi);
        if ($file === null) {
            return null;
        }

        $appunti = null;
        if (! empty($f['appunti'])) {
            $percorso = $this->trova($f['appunti'], ['json'], "{$dove}, appunti", $problemi);
            $letti = $percorso === null ? null : json_decode((string) file_get_contents($percorso), true);

            // Va bene sia la risposta intera della pagina degli appunti sia il
            // solo oggetto che sta dentro: si copia quello che si è salvato.
            if (is_array($letti) && array_key_exists('appunti', $letti)) {
                $letti = $letti['appunti'];
            }

            if ($percorso !== null && ! (is_array($letti) && isset($letti['larghezza'], $letti['altezza'], $letti['elementi']))) {
                $problemi[] = "{$dove}: {$f['appunti']} non contiene appunti (servono larghezza, altezza ed elementi). La foto si carica senza.";
            } elseif ($percorso !== null) {
                $appunti = $letti;
            }
        }

        return ['file' => $file, 'appunti' => $appunti];
    }

    /** @param  list<string>  $formati */
    private function trova(mixed $nome, array $formati, string $dove, array &$problemi): ?string
    {
        if (! is_string($nome) || $nome === '') {
            $problemi[] = "{$dove}: manca il nome del file.";

            return null;
        }

        // Solo dentro la cartella: «../» porterebbe il seeder a caricare nella
        // demo un file qualunque del server.
        $percorso = realpath($this->cartella.'/'.$nome);
        $base = realpath($this->cartella);
        if ($percorso === false || $base === false || ! str_starts_with($percorso, $base.DIRECTORY_SEPARATOR) || ! is_file($percorso)) {
            $problemi[] = "{$dove}: non trovo {$nome} nella cartella del materiale.";

            return null;
        }

        if (! in_array(strtolower(pathinfo($percorso, PATHINFO_EXTENSION)), $formati, true)) {
            $problemi[] = "{$dove}: {$nome} non è fra i formati ammessi qui (".implode(', ', $formati).').';

            return null;
        }

        return $percorso;
    }

    private function giorni(mixed $voce, string $dove, array &$problemi): ?int
    {
        $giorni = is_array($voce) ? ($voce['giorni'] ?? null) : null;

        if ($giorni === null) {
            return null;
        }

        if (! is_int($giorni)) {
            $problemi[] = "{$dove}: «giorni» deve essere un numero intero (-3 vuol dire tre giorni fa). Lo ignoro.";

            return null;
        }

        return $giorni;
    }

    /** @return list<string> */
    private function etichette(mixed $voce): array
    {
        $etichette = is_array($voce) ? ($voce['etichette'] ?? []) : [];

        return array_values(array_filter(array_map('strval', (array) $etichette), fn ($e) => trim($e) !== ''));
    }
}
