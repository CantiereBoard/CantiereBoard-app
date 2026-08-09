<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le lavorazioni nascono confermate.
 *
 * L'originale le faceva nascere da confermare, ma nell'uso reale è il contrario:
 * si inserisce quello che si è deciso di fare, e l'incertezza è l'eccezione da
 * segnalare. Con il valore predefinito invertito ci si trovava a spuntare
 * "confermata" su quasi tutte le righe, che è il segno che il difetto stava
 * dalla parte sbagliata.
 *
 * Le righe già esistenti non vengono toccate: il loro stato è un'informazione
 * inserita da qualcuno, non un valore predefinito da correggere.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lavorazioni', function (Blueprint $table) {
            $table->boolean('confermata')->default(true)->change();
        });
    }

    public function down(): void
    {
        Schema::table('lavorazioni', function (Blueprint $table) {
            $table->boolean('confermata')->default(false)->change();
        });
    }
};
