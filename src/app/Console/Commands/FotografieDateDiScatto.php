<?php

namespace App\Console\Commands;

use App\Models\Allegato;
use App\Models\FotoVerbale;
use App\Services\MiniatureFoto;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * La data di scatto delle foto caricate prima che la si leggesse.
 *
 * La cronologia delle foto del cantiere ordina su `scattata_il`, che dal
 * rilascio del modulo fotografie si legge al caricamento. Le foto di prima ce
 * l'hanno vuota: questo comando la legge dall'EXIF, e dove l'EXIF non c'è ci
 * mette il momento del caricamento — che è quello che la cronologia avrebbe
 * usato comunque, e così la riga non viene riletta al giro dopo.
 *
 * Gira ogni ora come la lettura del testo dei documenti: il primo giro dopo il
 * rilascio si porta in pari, gli altri non trovano niente da fare.
 */
class FotografieDateDiScatto extends Command
{
    protected $signature = 'fotografie:date-di-scatto';

    protected $description = 'Legge dall\'EXIF la data di scatto delle foto già caricate';

    public function handle(): int
    {
        $disco = Storage::disk('public');
        $lette = 0;

        $leggi = function ($foto) use ($disco, &$lette): void {
            $data = $disco->exists($foto->path) ? MiniatureFoto::dataDiScatto($disco->path($foto->path)) : null;

            $foto->newQuery()->whereKey($foto->getKey())->update(['scattata_il' => $data ?? $foto->created_at ?? now()]);
            $lette++;
        };

        Allegato::query()
            ->whereNull('scattata_il')
            ->select(['id', 'path', 'nome', 'mime', 'created_at'])
            ->chunkById(200, function ($righe) use ($leggi): void {
                // Solo le foto: un PDF allegato a una nota non ha una data di scatto.
                $righe->filter(fn (Allegato $a) => $a->isImmagine())->each($leggi);
            });

        FotoVerbale::query()
            ->whereNull('scattata_il')
            ->select(['id', 'path', 'created_at'])
            ->chunkById(200, fn ($righe) => $righe->each($leggi));

        $this->info("Foto lette: {$lette}.");

        return self::SUCCESS;
    }
}
