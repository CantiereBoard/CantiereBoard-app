<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * I provvedimenti del coordinatore per l'esecuzione: contestazioni,
 * segnalazioni al committente, comunicazioni all'ASL, sospensioni e riprese
 * (docs/verbali.md, «I provvedimenti del CSE»).
 *
 * Sono una terza specie di verbale (`verbali.tipo = 'provvedimento'`) e non
 * una tabella loro: hanno la stessa forma — data, testo, foto, a chi va, PDF
 * che parte per mail e non si tocca più — e il giorno in cui è nato `tipo` si
 * è scelto apposta una stringa per poter aggiungere una specie senza rifare il
 * resto. Le colonne nuove sono quelle che solo un provvedimento ha, e restano
 * vuote sugli altri verbali.
 *
 * - `provvedimento`: quale dei cinque (ProvvedimentiCse::SPECIE);
 * - `inosservanze`, `proposte`: le voci spuntate, per chiave;
 * - `termine_adeguamento`: entro quando l'impresa deve rimediare;
 * - `precedente_id`: il provvedimento da cui questo discende — la
 *   segnalazione dalla contestazione, la comunicazione all'ASL dalla
 *   segnalazione, la ripresa dalla sospensione. È la catena che l'organo di
 *   vigilanza chiede di vedere. `nullOnDelete`: eliminare il primo non deve
 *   portarsi via il secondo, che è già partito;
 * - `esito`, `esito_il`, `esito_note`: com'è andata, registrato **dopo**
 *   l'invio. Non fa parte del documento spedito, che resta com'era: è la
 *   risposta che si aspettava.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('verbali', function (Blueprint $table) {
            $table->string('provvedimento', 20)->nullable()->after('tipo');
            $table->json('inosservanze')->nullable()->after('contenuto');
            $table->json('proposte')->nullable()->after('inosservanze');
            $table->date('termine_adeguamento')->nullable()->after('proposte');
            $table->foreignId('precedente_id')->nullable()->after('termine_adeguamento')
                ->constrained('verbali')->nullOnDelete();
            $table->string('esito', 20)->nullable()->after('precedente_id');
            $table->date('esito_il')->nullable()->after('esito');
            $table->text('esito_note')->nullable()->after('esito_il');
        });
    }

    public function down(): void
    {
        Schema::table('verbali', function (Blueprint $table) {
            $table->dropConstrainedForeignId('precedente_id');
            $table->dropColumn(['provvedimento', 'inosservanze', 'proposte', 'termine_adeguamento', 'esito', 'esito_il', 'esito_note']);
        });
    }
};
