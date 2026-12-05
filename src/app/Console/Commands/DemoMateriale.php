<?php

namespace App\Console\Commands;

use App\Models\Allegato;
use App\Models\Disegno;
use Database\Seeders\Demo\MaterialeProprio;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Controlla il materiale della demo prima che lo carichi il ripristino.
 *
 * Legge `database/seeders/Demo/materiale/materiale.json` e dice cosa verrà
 * caricato e cosa no, senza toccare niente: si lancia dopo aver aggiunto un
 * disegno o una foto, invece di scoprire il nome sbagliato la mattina dopo
 * nel log. Che il server accetti davvero un DWG lo dice solo il caricamento:
 * per quello c'è `demo:ripristina`.
 *
 * Con `--appunti` e `--miniatura` fa l'altra metà del lavoro: le due cose che
 * si preparano nel programma (gli appunti disegnati sopra una foto, la
 * miniatura di una tavola) le copia dal database nella cartella, dove il
 * ripristino non le cancella. Si preparano da superadmin, l'unico che nella
 * demo può caricare, e si copiano prima della notte.
 */
class DemoMateriale extends Command
{
    protected $signature = 'demo:materiale
                            {--appunti= : Copia nella cartella gli appunti della foto con questo id}
                            {--miniatura= : Copia nella cartella la miniatura della tavola con questo id}
                            {--elenco : Elenca le foto con appunti e le tavole con miniatura, con il loro id}';

    protected $description = 'Controlla il materiale della demo (disegni e foto in database/seeders/Demo/materiale)';

    public function handle(): int
    {
        $materiale = new MaterialeProprio;

        if ($this->option('elenco')) {
            return $this->elenco();
        }

        if ($this->option('appunti') !== null || $this->option('miniatura') !== null) {
            return $this->copia($materiale);
        }

        if (! $materiale->presente()) {
            $this->warn('Non c\'è materiale: manca '.$materiale->cartella().'/materiale.json.');
            $this->line('La demo usa solo i disegni e le foto generati. Il formato del file è in docs/demo.md.');

            return self::SUCCESS;
        }

        ['cantieri' => $cantieri, 'problemi' => $problemi] = $materiale->leggi();

        foreach ($cantieri as $chiave => ['disegni' => $disegni, 'foto' => $foto]) {
            $this->info($chiave);

            foreach ($disegni as $d) {
                $fotoNeiPunti = array_sum(array_map(fn ($p) => count($p['foto']), $d['punti']));
                $this->line(sprintf(
                    '  disegno  %s  «%s»%s, %d punti con %d foto',
                    basename($d['file']),
                    $d['nome'],
                    $d['miniatura'] ? ', con miniatura' : '',
                    count($d['punti']),
                    $fotoNeiPunti,
                ));
            }

            foreach ($foto as $f) {
                $this->line(sprintf(
                    '  foto     %s%s%s',
                    basename($f['file']),
                    $f['giorni'] !== null ? sprintf(', %+d giorni', $f['giorni']) : '',
                    $f['appunti'] ? ', con appunti' : '',
                ));
            }
        }

        if ($problemi === []) {
            $this->info('Tutto a posto.');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->error('Da sistemare (al ripristino queste voci si saltano):');
        foreach ($problemi as $problema) {
            $this->line('  - '.$problema);
        }

        return self::FAILURE;
    }

    /** Gli id da dare a --appunti e --miniatura, che nell'interfaccia non si vedono. */
    private function elenco(): int
    {
        $foto = Allegato::withoutGlobalScopes()->whereNotNull('appunti')->latest('updated_at')->limit(30)->get();
        $this->info('Foto con appunti');
        $this->table(['id', 'file', 'aggiornata'], $foto->map(fn (Allegato $a) => [$a->id, $a->nome, $a->updated_at?->format('d/m H:i')])->all());

        $tavole = Disegno::withoutGlobalScopes()->whereNotNull('miniatura_path')->latest('updated_at')->limit(30)->get();
        $this->info('Tavole con miniatura');
        $this->table(['id', 'nome', 'cantiere'], $tavole->map(fn (Disegno $d) => [$d->id, $d->nome, $d->cantiere_id])->all());

        return self::SUCCESS;
    }

    private function copia(MaterialeProprio $materiale): int
    {
        if (! is_dir($materiale->cartella())) {
            mkdir($materiale->cartella(), 0775, true);
        }

        if ($id = $this->option('appunti')) {
            $foto = Allegato::withoutGlobalScopes()->find($id);
            if ($foto === null || empty($foto->appunti)) {
                $this->error("La foto {$id} non c'è, o non ha appunti salvati.");

                return self::FAILURE;
            }

            $nome = Str::slug(pathinfo((string) $foto->nome, PATHINFO_FILENAME) ?: "foto-{$id}").'.appunti.json';
            file_put_contents($materiale->cartella().'/'.$nome, json_encode(['appunti' => $foto->appunti], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $this->info("Appunti copiati in {$nome}.");
            $this->line("Nel materiale.json, sulla foto: \"appunti\": \"{$nome}\" (con lo stesso file della foto, {$foto->nome}).");
        }

        if ($id = $this->option('miniatura')) {
            $tavola = Disegno::withoutGlobalScopes()->find($id);
            if ($tavola === null || ! $tavola->miniatura_path || ! Storage::disk('public')->exists($tavola->miniatura_path)) {
                $this->error("La tavola {$id} non c'è, o non ha ancora una miniatura: aprila una volta nel programma.");

                return self::FAILURE;
            }

            $nome = Str::slug($tavola->nome ?: "tavola-{$id}").'.png';
            copy(Storage::disk('public')->path($tavola->miniatura_path), $materiale->cartella().'/'.$nome);
            $this->info("Miniatura copiata in {$nome}.");
            $this->line("Nel materiale.json, sul disegno: \"miniatura\": \"{$nome}\".");
        }

        return self::SUCCESS;
    }
}
