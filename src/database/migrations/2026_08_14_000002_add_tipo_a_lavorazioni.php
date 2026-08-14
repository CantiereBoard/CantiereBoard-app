<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le milestone: date che contano, senza durata.
 *
 * «Consegna del cantiere», «fine ponteggi», «collaudo». Non sono lavorazioni
 * più corte — sono un istante, e vanno lette come tali: nel diagramma un rombo
 * invece di una barra, e nessuna maniglia da tirare.
 *
 * ## Perché una colonna e non una tabella
 *
 * Una milestone sta nell'elenco insieme alle lavorazioni, si riordina insieme a
 * loro, può dipendere da una lavorazione e avere un promemoria. Una tabella
 * separata avrebbe voluto dire duplicare ordinamento, dipendenze e promemoria
 * per poi rifonderli in una sola lista a ogni lettura.
 *
 * ## Perché data_fine resta valorizzata
 *
 * Una milestone ha `data_fine = data_inizio`: un giorno solo. Metterci NULL
 * sarebbe sembrato più pulito e avrebbe rotto cinque cose che oggi funzionano
 * — il CHECK `lavorazioni_date_appaiate`, lo scope `datate()`, `haDate()`,
 * l'UPDATE di traslazione (`DATE_ADD(NULL, …)` viola il CHECK) e il DTEND
 * esclusivo del feed iCalendar. La durata zero, invece, tutti questi la
 * trattano già bene.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lavorazioni', function (Blueprint $table) {
            // Stringa e non booleano: il giorno che servisse un terzo tipo
            // — una consegna, una sospensione — si aggiunge un valore invece
            // di una colonna.
            $table->string('tipo', 20)->default('lavorazione')->after('nome');
        });
    }

    public function down(): void
    {
        Schema::table('lavorazioni', function (Blueprint $table) {
            $table->dropColumn('tipo');
        });
    }
};
