<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Le cose da fare in studio hanno una priorità: alta, media o bassa.
 *
 * ## Perché solo in studio
 *
 * In cantiere l'elenco lo si guarda **sul posto**, e lì l'ordine lo decide il
 * giro che si sta facendo: il parapetto del secondo piano si controlla quando
 * si è al secondo piano, non perché qualcuno l'ha segnato urgente. Alla
 * scrivania invece le voci di dieci cantieri arrivano tutte insieme e la
 * domanda vera è quale prendere adesso: è lì che la priorità serve, ed è lì
 * che qualcuno si prende il tempo di sceglierla.
 *
 * Chiederla anche in cantiere vorrebbe dire mettere una scelta in più davanti a
 * chi scrive di corsa dal telefono con i guanti addosso, e chi scrive di corsa
 * lascia il valore predefinito: una colonna piena di «media» che non ordina
 * niente e fa credere che qualcuno abbia deciso.
 *
 * ## Perché tre e non cinque
 *
 * Con cinque livelli nessuno usa i due di mezzo, e il quarto e il quinto
 * diventano sinonimi discussi ogni volta. Tre si scelgono senza pensarci — più
 * importante del resto, normale, quando capita — e restano confrontabili anche
 * fra persone diverse.
 *
 * ## Perché una stringa e non un numero
 *
 * Come `ambito`: nel database si legge cosa vuol dire senza tenere a mente che
 * 3 era «alta». L'ordinamento per importanza è una scelta di presentazione — si
 * fa dove si mostra l'elenco — e non vale la pena renderlo illeggibile qui.
 *
 * ## Niente indice nuovo
 *
 * La dashboard filtra le alte, ma lo fa sulle voci **già aperte dei cantieri
 * visibili**: quelle le ha selezionate `cose_da_fare_elenco`, e sono poche
 * decine. Un indice su `priorita` verrebbe scartato dal pianificatore e
 * resterebbe da mantenere a ogni scrittura.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cose_da_fare', function (Blueprint $table) {
            // Accanto ad `ambito`, che è la colonna che decide se questa ha un
            // senso: nulla sulle voci di cantiere, dove la priorità non si
            // chiede e non si mostra.
            $table->string('priorita', 10)->nullable()->after('ambito');
        });

        // Le voci di studio già scritte partono da «media»: nessuno le ha
        // classificate, e metterle alte o basse vorrebbe dire decidere al posto
        // loro — in un caso riempiendo la dashboard di roba mai giudicata
        // urgente, nell'altro nascondendo per sempre voci che magari lo erano.
        DB::table('cose_da_fare')->where('ambito', 'studio')->update(['priorita' => 'media']);
    }

    public function down(): void
    {
        Schema::table('cose_da_fare', function (Blueprint $table) {
            $table->dropColumn('priorita');
        });
    }
};
