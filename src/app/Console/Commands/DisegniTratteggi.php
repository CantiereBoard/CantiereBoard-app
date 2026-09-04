<?php

namespace App\Console\Commands;

use App\Models\Disegno;
use App\Services\TratteggiDxf;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Rende pieni i tratteggi troppo fitti delle tavole già caricate.
 *
 * Le tavole nuove ci passano da sole al caricamento (vedi
 * `DisegnoController::preparaVista`). Questo comando serve una volta sola, per
 * quelle che c'erano prima: sono proprio loro il motivo per cui la correzione
 * esiste, e lasciarle lente in attesa che qualcuno le ricarichi vorrebbe dire
 * non aver risolto niente.
 *
 * Si tocca **solo il file derivato** che il browser legge. L'originale — il DWG
 * o il DXF caricato, quello che si riscarica per aprirlo in CAD — non viene
 * nemmeno aperto.
 */
class DisegniTratteggi extends Command
{
    protected $signature = 'disegni:tratteggi
                            {--prova : Dice cosa cambierebbe senza scrivere niente}
                            {--id=* : Solo questi disegni, invece di tutti}';

    protected $description = 'Rende pieni i tratteggi troppo fitti delle tavole già caricate';

    public function handle(TratteggiDxf $tratteggi): int
    {
        $disco = Storage::disk('public');
        $prova = (bool) $this->option('prova');

        $disegni = Disegno::query()
            ->whereNotNull('dxf_path')
            ->when($this->option('id'), fn ($q, $ids) => $q->whereIn('id', $ids))
            ->orderBy('id')
            ->get(['id', 'nome', 'dxf_path']);

        if ($disegni->isEmpty()) {
            $this->info('Nessuna tavola da guardare.');

            return self::SUCCESS;
        }

        $toccate = 0;
        $cambiatiTotali = 0;

        foreach ($disegni as $disegno) {
            if (! $disco->exists($disegno->dxf_path)) {
                $this->warn("· {$disegno->id} «{$disegno->nome}»: il file di visualizzazione non c'è più.");

                continue;
            }

            $vista = $disco->path($disegno->dxf_path);
            $accanto = $vista.'.tratteggi';

            try {
                $cambiati = $tratteggi->normalizza($vista, $accanto);
            } catch (RuntimeException $e) {
                $this->warn("· {$disegno->id} «{$disegno->nome}»: {$e->getMessage()}");

                if (is_file($accanto)) {
                    @unlink($accanto);
                }

                continue;
            }

            if ($cambiati === 0) {
                @unlink($accanto);

                continue;
            }

            $toccate++;
            $cambiatiTotali += $cambiati;

            if ($prova) {
                @unlink($accanto);
                $this->line("· {$disegno->id} «{$disegno->nome}»: {$cambiati} tratteggi da rendere pieni");

                continue;
            }

            // Si scrive accanto e si sostituisce: interrompersi a metà
            // lascerebbe una tavola monca al posto di una lenta.
            rename($accanto, $vista);
            $this->line("· {$disegno->id} «{$disegno->nome}»: {$cambiati} tratteggi resi pieni");
        }

        $this->newLine();
        $this->info($prova
            ? "Da correggere: {$toccate} tavole su {$disegni->count()}, {$cambiatiTotali} tratteggi in tutto."
            : "Corrette {$toccate} tavole su {$disegni->count()}, {$cambiatiTotali} tratteggi in tutto.");

        return self::SUCCESS;
    }
}
