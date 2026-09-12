<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Attivo in cantiere» per ogni impresa e artigiano associato.
 *
 * Un'impresa che ha finito il suo lavoro resta associata al cantiere — è la
 * storia di chi ci ha lavorato, e i verbali e le lavorazioni la nominano — ma
 * le sue scadenze non riguardano più nessuno. Finora continuavano a comparire
 * fra le cose da sistemare, e l'unico modo di zittirle era staccarla dal
 * cantiere, cioè cancellare quella storia.
 *
 * Sta sul pivot e non sull'anagrafica: la stessa impresa può aver finito su un
 * cantiere ed essere in piena attività su un altro.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Vero per quelle che ci sono già: erano tutte attive per definizione,
        // visto che il contrario non si poteva dire.
        Schema::table('cantiere_impresa', function (Blueprint $table) {
            $table->boolean('attivo')->default(true)->after('ruolo');
        });

        Schema::table('cantiere_artigiano', function (Blueprint $table) {
            $table->boolean('attivo')->default(true)->after('artigiano_id');
        });
    }

    public function down(): void
    {
        Schema::table('cantiere_impresa', function (Blueprint $table) {
            $table->dropColumn('attivo');
        });

        Schema::table('cantiere_artigiano', function (Blueprint $table) {
            $table->dropColumn('attivo');
        });
    }
};
