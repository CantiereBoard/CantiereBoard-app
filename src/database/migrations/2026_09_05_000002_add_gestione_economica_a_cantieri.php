<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Su un cantiere si può decidere di non parlare di soldi.
 *
 * ## Perché non è un modulo
 *
 * I moduli dicono *quali strumenti* si usano su un cantiere — la sicurezza, il
 * gantt, i disegni — e si accendono a chi ne ha diritto. Questa è una cosa più
 * fine: dentro la pianificazione, che resta accesa, si tolgono gli importi
 * delle lavorazioni e i preventivi a forfait.
 *
 * Serve perché non tutti i cantieri passano dallo stesso ufficio. Un direttore
 * lavori che segue il cantiere di un condominio non gestisce le cifre — le
 * gestisce l'impresa con il committente — e trovarsi in ogni schermata un
 * totale in euro che non gli compete è, nel migliore dei casi, rumore; nel
 * peggiore, un numero sbagliato mostrato a chi non doveva vederlo. Su altri
 * cantieri, invece, il preventivo è il punto.
 *
 * ## Acceso di partenza
 *
 * `true` per i cantieri che ci sono già, e per i nuovi: chi ha inserito importi
 * finora non deve trovarseli spariti, e chi non li ha inseriti non ha niente da
 * vedere comunque.
 *
 * ## Spegnere non cancella
 *
 * Gli importi e i preventivi restano nel database. Spegnere è una scelta di
 * presentazione, non un'eliminazione: si riaccende e si ritrova tutto. Il
 * server però smette di accettarne di nuovi, o l'interfaccia direbbe una cosa e
 * l'API un'altra.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cantieri', function (Blueprint $table) {
            // Accanto alla scelta dei moduli, che è la decisione della stessa
            // famiglia: cosa si usa su questo cantiere.
            $table->boolean('gestione_economica')->default(true)->after('moduli');
        });
    }

    public function down(): void
    {
        Schema::table('cantieri', function (Blueprint $table) {
            $table->dropColumn('gestione_economica');
        });
    }
};
