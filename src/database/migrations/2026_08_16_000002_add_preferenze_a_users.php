<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le preferenze personali di un utente.
 *
 * Un JSON e non una colonna per opzione: sono scelte di come si guarda
 * l'applicazione, nascono una alla volta e non si interrogano mai in SQL —
 * nessuno chiederà mai «quanti utenti nascondono le lavorazioni in ritardo».
 * Una colonna per ognuna vorrebbe dire una migrazione per ogni casella di
 * spunta.
 *
 * Il prezzo è che il database non sa cosa c'è dentro: le chiavi valide le
 * conosce solo il codice, che infatti le elenca in un posto solo
 * (PreferenzeController) invece di accettare qualunque cosa arrivi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('preferenze')->nullable()->after('role');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('preferenze');
        });
    }
};
