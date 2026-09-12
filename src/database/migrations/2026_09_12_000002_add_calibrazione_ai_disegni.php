<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La calibrazione di una tavola: quante unità di disegno fanno un'unità vera.
 *
 * Serve alle planimetrie in **PDF**. Un DXF dichiara le proprie unità
 * (`$INSUNITS`) e allora un'unità di disegno *è* un millimetro o un metro: la
 * colonna `unita` basta a dirlo. Un PDF invece è un foglio stampato, e le sue
 * coordinate sono punti tipografici — 1/72 di pollice — che del mondo vero non
 * dicono niente: senza sapere la scala del disegno, `120 punti` non è una
 * misura, è un numero.
 *
 * Si ricava misurando qualcosa di noto — il lato di una stanza, un interasse —
 * e dicendo quanto è davvero: `calibrazione` diventa il rapporto fra i due, e
 * da lì in poi il metro parla in metri.
 *
 * Nulla vuol dire «una unità di disegno vale una unità»: è il caso dei DXF e
 * dei DWG, che restano come sono.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('disegni', function (Blueprint $table) {
            // Decimale e non float: è un numero che l'utente vede tornare
            // indietro identico a come l'ha prodotto, e sei decimali coprono
            // anche le tavole in millimetri su un PDF in punti.
            $table->decimal('calibrazione', 16, 6)->nullable()->after('unita');
        });
    }

    public function down(): void
    {
        Schema::table('disegni', function (Blueprint $table) {
            $table->dropColumn('calibrazione');
        });
    }
};
