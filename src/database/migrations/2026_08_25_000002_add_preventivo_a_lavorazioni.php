<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Una lavorazione compresa in un preventivo a forfait.
 *
 * Le due strade per dire quanto vale una lavorazione sono alternative, mai
 * insieme:
 *
 * - `importo` — quella lavorazione costa quella cifra;
 * - `preventivo_id` — quella lavorazione è **dentro** un forfait già pattuito,
 *   e una cifra sua non ce l'ha per costruzione.
 *
 * Il CHECK impedisce che convivano, ed è nel database e non solo nel validatore
 * per la stessa ragione degli altri vincoli sulle lavorazioni: un import CSV o
 * un comando da console non passano dal controller, e un totale che conta due
 * volte gli stessi soldi è un errore che nessuno nota finché non firma.
 *
 * `nullOnDelete` e non `cascadeOnDelete`: cancellare un preventivo non deve
 * cancellare le lavorazioni: quelle restano, il lavoro è ancora da fare. Perdono
 * il collegamento e tornano a essere lavorazioni senza importo — che è
 * esattamente ciò che sono diventate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lavorazioni', function (Blueprint $table) {
            $table->foreignId('preventivo_id')
                ->nullable()
                ->after('importo')
                ->constrained('preventivi')
                ->nullOnDelete();
        });

        DB::statement(
            'ALTER TABLE lavorazioni ADD CONSTRAINT lavorazioni_importo_o_forfait '.
            'CHECK (preventivo_id IS NULL OR importo IS NULL)'
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE lavorazioni DROP CONSTRAINT lavorazioni_importo_o_forfait');

        Schema::table('lavorazioni', function (Blueprint $table) {
            $table->dropConstrainedForeignId('preventivo_id');
        });
    }
};
