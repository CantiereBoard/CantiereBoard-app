<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quanto vale una lavorazione.
 *
 * Serve a rispondere a due domande che sul cantiere si fanno di continuo:
 * «quanto vale in tutto questo programma?» e «quanto ne abbiamo maturato a
 * oggi?».
 *
 * ## Perché `decimal` e non un float
 *
 * I soldi in virgola mobile si sommano male: `0.1 + 0.2` non fa `0.3`, e su
 * qualche centinaio di righe l'errore diventa visibile proprio dove non deve
 * esserlo. `decimal(12,2)` regge fino a 9.999.999.999,99 — abbondante per un
 * cantiere, e comunque esatto.
 *
 * ## Perché nullable
 *
 * Un importo mancante non è zero: è «non lo so ancora». Lo zero direbbe che
 * quella lavorazione non vale niente, e sommarlo ai totali come se fosse un
 * dato certo darebbe un numero falsamente preciso. Le righe senza importo
 * vengono contate a parte, così chi guarda il totale sa quanto manca.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lavorazioni', function (Blueprint $table) {
            $table->decimal('importo', 12, 2)->nullable()->after('avanzamento');
        });
    }

    public function down(): void
    {
        Schema::table('lavorazioni', function (Blueprint $table) {
            $table->dropColumn('importo');
        });
    }
};
