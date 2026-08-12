<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Archiviazione di cantieri, imprese e artigiani.
 *
 * Un cantiere chiuso, un'impresa con cui non si lavora più: restano dati validi
 * — i documenti vanno conservati, i verbali pure — ma ingombrano gli elenchi di
 * tutti i giorni. Archiviare li toglie di mezzo senza toccarli.
 *
 * Non è una cancellazione differita e non usa `SoftDeletes`: quelle righe sono
 * a tutti gli effetti presenti, si possono ancora aprire e leggere, e vanno
 * escluse solo dagli elenchi correnti. Confonderle con le eliminate avrebbe
 * significato nasconderle anche dove servono.
 *
 * Una data e non un booleano: sapere *quando* è stato archiviato costa una
 * colonna sola e risponde a una domanda che prima o poi arriva.
 */
return new class extends Migration
{
    private array $tabelle = ['cantieri', 'imprese', 'artigiani'];

    public function up(): void
    {
        foreach ($this->tabelle as $tabella) {
            Schema::table($tabella, function (Blueprint $table) {
                $table->timestamp('archiviato_il')->nullable();
                // Gli elenchi filtrano su questa colonna a ogni caricamento.
                $table->index('archiviato_il');
            });
        }
    }

    public function down(): void
    {
        foreach ($this->tabelle as $tabella) {
            Schema::table($tabella, function (Blueprint $table) {
                $table->dropIndex([$table->getTable().'_archiviato_il_index']);
                $table->dropColumn('archiviato_il');
            });
        }
    }
};
