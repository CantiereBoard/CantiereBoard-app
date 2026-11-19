<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Il lavoro pubblico e il suo RUP.
 *
 * In un'opera pubblica c'è una figura in più, il responsabile unico del
 * progetto (D.Lgs. 36/2023), che per il D.Lgs. 81/2008 è anche il responsabile
 * dei lavori (art. 89 c. 1 lett. c): firma, riceve i documenti, compare nel PSC
 * e nel fascicolo accanto al committente. Come le altre figure è un tecnico
 * dell'anagrafica, scelto e non ribattuto a mano.
 *
 * `lavoro_pubblico` è una colonna a sé e non «c'è un RUP»: un appalto pubblico
 * resta pubblico anche prima che il RUP sia scritto, ed è proprio allora che il
 * PSC deve dire che manca. Un cantiere privato non ha RUP: il controller lo
 * svuota quando la spunta si toglie.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cantieri', function (Blueprint $table) {
            $table->boolean('lavoro_pubblico')->default(false)->after('committente_email');
            $table->foreignId('rup_tecnico_id')->nullable()->after('cse_tecnico_id')
                ->constrained('tecnici')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('cantieri', function (Blueprint $table) {
            $table->dropConstrainedForeignId('rup_tecnico_id');
            $table->dropColumn('lavoro_pubblico');
        });
    }
};
