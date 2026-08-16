<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le cose da fare si dividono in due, e si commentano.
 *
 * ## Perché due elenchi e non uno con un'etichetta
 *
 * «Controllare il parapetto al secondo piano» e «mandare il POS al committente»
 * non si guardano nello stesso momento: il primo lo si legge sul posto, con il
 * telefono in mano; il secondo alla scrivania, prima o dopo. Un elenco solo con
 * un'etichetta costringerebbe a filtrare ogni volta per vedere quello che
 * serve adesso.
 *
 * `ambito` è una stringa e non un booleano `in_cantiere`: il giorno che
 * servisse un terzo elenco — «da chiedere al committente» — si aggiunge un
 * valore invece di una colonna.
 *
 * ## Perché i commenti sono righe
 *
 * Una cosa da fare in cantiere si segue nel tempo: un sopralluogo scopre il
 * problema, quello dopo dice a che punto è. Un campo «dettaglio» unico si
 * sovrascriverebbe a ogni visita e perderebbe proprio la storia che serve
 * ricostruire. Ogni commento porta la sua data, il suo autore e — se serve — la
 * sua foto: quella del giorno in cui è stato scritto, non l'ultima.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cose_da_fare', function (Blueprint $table) {
            // 'cantiere' | 'studio'. Le voci già scritte restano in cantiere:
            // è il posto da cui nasce questa lista.
            $table->string('ambito', 20)->default('cantiere')->after('cantiere_id');
            $table->index(['cantiere_id', 'ambito', 'fatto_il'], 'cose_da_fare_elenco');
        });

        Schema::create('commenti_cosa_da_fare', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cosa_da_fare_id')->constrained('cose_da_fare')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->text('testo');

            // Una foto per commento: quella di quel giorno. Stesso disco dei
            // documenti, stesso controllo di accesso.
            $table->string('foto_path')->nullable();
            $table->string('foto_nome')->nullable();

            $table->timestamps();

            $table->index(['cosa_da_fare_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commenti_cosa_da_fare');

        Schema::table('cose_da_fare', function (Blueprint $table) {
            $table->dropIndex('cose_da_fare_elenco');
            $table->dropColumn('ambito');
        });
    }
};
