<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Colore di un'impresa o di un artigiano **su un singolo cantiere**.
 *
 * Il colore serve a distinguere le barre del Gantt fra loro, e la leggibilità
 * è una proprietà dell'insieme: su un cantiere con tre imprese servono tre
 * colori distanti, su un altro le stesse imprese convivono con altre e la
 * scelta giusta cambia. Un colore unico per anagrafica non può soddisfare
 * entrambi.
 *
 * Resta nullable: senza scelta esplicita vale quello dell'anagrafica, che a sua
 * volta ha un valore predefinito. Nessun cantiere esistente cambia aspetto.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['cantiere_impresa', 'cantiere_artigiano'] as $tabella) {
            Schema::table($tabella, function (Blueprint $table) {
                $table->string('colore', 7)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['cantiere_impresa', 'cantiere_artigiano'] as $tabella) {
            Schema::table($tabella, function (Blueprint $table) {
                $table->dropColumn('colore');
            });
        }
    }
};
