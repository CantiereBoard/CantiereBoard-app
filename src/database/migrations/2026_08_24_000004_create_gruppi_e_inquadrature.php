<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * I due modi di mettersi a posto un disegno prima di guardarlo: quali livelli
 * accendere e dove inquadrare.
 *
 * **I gruppi di livelli** sono scorciatoie. Una tavola di progetto ha cinquanta
 * livelli e nessuno li accende a uno a uno: si vuole «l'idraulica» — muri più
 * sanitari più colonne di scarico — e basta. Il gruppo è quell'elenco con un
 * nome sopra: si tocca, e restano accesi quelli e spenti tutti gli altri.
 *
 * **Le inquadrature** sono pezzi di disegno a cui si torna: il bagno del primo
 * piano, il vano scala, il particolare del cordolo. Su una tavola grande
 * ritrovarli a forza di trascinamenti è un lavoro che si rifà ogni volta.
 *
 * Appartengono al **disegno** e non al cantiere. Sarebbe stato comodo il
 * contrario — le tavole di una commessa escono dallo stesso modello di studio e
 * hanno gli stessi livelli — ma le due cose non sono la stessa: la sezione ha
 * livelli che la pianta non ha, e l'inquadratura del bagno su una tavola in
 * scala diversa non vuol dire niente. Si ereditano invece per scelta, una
 * tavola alla volta, e chi eredita decide cosa prendersi.
 *
 * Le coordinate delle inquadrature sono quelle **del disegno**, assolute: sono
 * le stesse che il progettista vede nel suo CAD. Il visualizzatore lavora su
 * coordinate traslate — sposta tutto vicino allo zero per non perdere precisione
 * sui numeri grandi — ma quella traslazione dipende dal file, e salvarla qui
 * renderebbe l'inquadratura inservibile su qualunque altra tavola.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gruppi_livelli', function (Blueprint $table) {
            $table->id();
            $table->foreignId('disegno_id')->constrained('disegni')->cascadeOnDelete();

            $table->string('nome', 60);

            // I nomi dei livelli come stringhe e non come chiavi: i livelli non
            // sono entità del database, sono quello che c'è scritto nel file.
            // Un livello rinominato nella revisione nuova esce dal gruppo da
            // solo, ed è giusto così — meglio che un riferimento a un livello
            // che non esiste più.
            $table->json('livelli');

            $table->timestamps();

            // Due gruppi con lo stesso nome sarebbero indistinguibili proprio
            // dove si cerca in fretta.
            $table->unique(['disegno_id', 'nome']);
        });

        Schema::create('inquadrature', function (Blueprint $table) {
            $table->id();
            $table->foreignId('disegno_id')->constrained('disegni')->cascadeOnDelete();

            $table->string('nome', 60);

            // Il rettangolo, in coordinate del disegno. `double` e non decimal:
            // sono coordinate di un CAD, non importi, e possono valere tanto
            // 0,003 quanto 3.000.000.
            $table->double('min_x');
            $table->double('min_y');
            $table->double('max_x');
            $table->double('max_y');

            $table->timestamps();

            $table->unique(['disegno_id', 'nome']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inquadrature');
        Schema::dropIfExists('gruppi_livelli');
    }
};
