<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * I due coordinatori della sicurezza: quello per la progettazione (CSP) e
 * quello per l'esecuzione (CSE).
 *
 * Sono figure di legge — le nomina il committente quando in cantiere c'è più
 * di un'impresa — e su un cantiere si cercano per nome tutti i giorni: il CSE
 * è chi va convocato quando succede qualcosa, il CSP è chi ha scritto il piano
 * che si sta applicando. Finora l'unico contatto scritto era il direttore dei
 * lavori, e gli altri due restavano in testa a qualcuno o in una mail vecchia.
 *
 * **Nome ed email come per il direttore lavori**, non una relazione con
 * `users`. Il coordinatore è spesso un professionista esterno che un account
 * qui non ce l'ha e non lo avrà mai; e quando invece è un collega, quello che
 * serve è comunque il suo nome e la sua email — l'elenco degli utenti serve a
 * compilare i due campi in fretta, non a legarli. Un riferimento avrebbe
 * aggiunto la domanda «e se quell'utente viene eliminato?» in cambio di niente.
 *
 * **CSP e CSE possono essere la stessa persona**, ed è il caso più comune sui
 * cantieri piccoli: sono due campi distinti proprio perché la legge li tiene
 * distinti, e chi li compila uguali lo sta dicendo apposta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cantieri', function (Blueprint $table) {
            $table->string('csp_nome')->nullable()->after('direttore_lavori_email');
            $table->string('csp_email')->nullable()->after('csp_nome');
            $table->string('cse_nome')->nullable()->after('csp_email');
            $table->string('cse_email')->nullable()->after('cse_nome');
        });
    }

    public function down(): void
    {
        Schema::table('cantieri', function (Blueprint $table) {
            $table->dropColumn(['csp_nome', 'csp_email', 'cse_nome', 'cse_email']);
        });
    }
};
