<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Il nome con cui chi riceve un link vede gli interruttori.
 *
 * I livelli di un DWG si chiamano «A-ARRD-FURN» o «0_impianti_el_v3»: per chi
 * li ha disegnati è un nome, per l'impresa che apre il link in cantiere è un
 * codice. Chi manda il link può dare a ogni interruttore un nome da leggere
 * («Arredi», «Impianto elettrico»), che vale solo per quel link: il livello
 * nel file e nello studio resta com'è.
 *
 * Un elenco di coppie `{livello, nome}` e non un oggetto nome → etichetta: il
 * livello «0», che c'è in ogni DXF, in PHP diventerebbe una chiave intera, e
 * un oggetto con le chiavi 0, 1, 2 torna indietro come elenco. Null vuol dire
 * che tutti gli interruttori si chiamano come il loro livello.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('link_disegni', function (Blueprint $table) {
            $table->json('etichette')->nullable()->after('interruttori');
        });
    }

    public function down(): void
    {
        Schema::table('link_disegni', function (Blueprint $table) {
            $table->dropColumn('etichette');
        });
    }
};
