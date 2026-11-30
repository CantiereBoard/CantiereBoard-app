<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * I nomi dei pezzi di una lavorazione interrotta: il ponteggio che si monta,
 * resta su e poi si smonta; l'intonaco che è rinzaffo prima della pausa e
 * finitura dopo.
 *
 * Il nome di ogni pezzo **dopo il primo** sta dentro la pausa che lo precede,
 * nel JSON di `interruzioni` (`[{dal, giorni, nome}]`): è il nome del lavoro
 * che riprende. Legato alla pausa, segue lei quando le pause si riordinano, si
 * fondono o si spostano trascinando un pezzo — un elenco di nomi a parte,
 * allineato per posizione, a ogni pausa tolta finirebbe sul pezzo sbagliato.
 *
 * Il primo pezzo non ha una pausa davanti, e il suo nome sta qui. Senza
 * interruzioni non c'è un primo pezzo e la colonna torna vuota.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lavorazioni', function (Blueprint $table) {
            $table->string('nome_primo_tratto')->nullable()->after('interruzioni');
        });
    }

    public function down(): void
    {
        Schema::table('lavorazioni', function (Blueprint $table) {
            $table->dropColumn('nome_primo_tratto');
        });
    }
};
