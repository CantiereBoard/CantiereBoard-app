<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Moduli usati da un singolo cantiere.
 *
 * È il terzo livello dopo l'organizzazione e l'utente, ma è di natura diversa e
 * per questo non ha una tabella pivot come gli altri due:
 *
 *  - `module_organization` e `module_user` sono **concessioni**: dicono chi ha
 *    diritto di usare cosa, hanno una scadenza, e riguardano la vendita;
 *  - questo è una **scelta d'uso**: su questo cantiere seguo i documenti ma non
 *    la pianificazione. Non c'è niente da datare né da fatturare.
 *
 * `null` significa **tutti i moduli disponibili**, ed è il valore con cui
 * restano i cantieri già esistenti: nessun backfill, e per chi c'era non cambia
 * niente. Un elenco esplicito limita a quello.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cantieri', function (Blueprint $table) {
            $table->json('moduli')->nullable()->after('stato');
        });
    }

    public function down(): void
    {
        Schema::table('cantieri', function (Blueprint $table) {
            $table->dropColumn('moduli');
        });
    }
};
