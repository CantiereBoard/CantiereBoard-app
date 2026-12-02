<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un cantiere può presentarsi con il nome dello studio o con quello di una
 * persona.
 *
 * Chi lavora in uno studio segue anche incarichi suoi: lì il verbale, il
 * sollecito e il cronoprogramma devono portare il suo nome e il suo logo, non
 * quelli dello studio che lo ospita nel gestionale.
 *
 * - `users.profilo_personale`: come la persona si presenta (nome, sottotitolo,
 *   sito, percorso del logo). JSON come `preferenze`, ma a parte: quelle dicono
 *   come uno lavora, questo come si firma, e la pagina delle preferenze le
 *   riscrive senza sapere niente del logo.
 * - `cantieri.intestazione_personale`: falso vale «dello studio», che è quello
 *   che facevano tutti i cantieri di prima. Un sì/no e non un elenco di
 *   intestatari: la persona è sempre il proprietario del cantiere (vedi
 *   `Cantiere::intestazione()`), e un nome scelto a parte resterebbe indietro
 *   quando la proprietà passa a un altro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('profilo_personale')->nullable()->after('preferenze');
        });

        Schema::table('cantieri', function (Blueprint $table) {
            $table->boolean('intestazione_personale')->default(false)->after('stato');
        });
    }

    public function down(): void
    {
        Schema::table('cantieri', function (Blueprint $table) {
            $table->dropColumn('intestazione_personale');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('profilo_personale');
        });
    }
};
