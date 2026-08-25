<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le etichette delle cose da fare in studio: telefonata, mail, disegno…
 *
 * ## Perché solo in studio
 *
 * Le due liste rispondono a due domande diverse. In cantiere conta *dove* è il
 * problema, e la voce lo dice già da sé — «il parapetto al secondo piano». In
 * studio conta invece *che genere di lavoro* è: una telefonata si fa in tre
 * minuti fra due appuntamenti, un disegno vuole mezza giornata davanti allo
 * schermo. Chi guarda la lista alla scrivania sceglie cosa fare adesso in base
 * a quello, e l'etichetta è la sola cosa che glielo dice a colpo d'occhio.
 *
 * ## Perché le decide l'amministratore
 *
 * Un elenco che ognuno allunga per conto proprio si riempie in un mese di
 * «telefonata», «Telefonata», «tel.» e «chiamare»: tre etichette per la stessa
 * cosa, e nessuna che serva a filtrare. Restano poche e condivise, come le
 * mansioni — che per la stessa ragione sono già in mano agli amministratori.
 *
 * ## Icona e colore, non solo il nome
 *
 * Una lista di venti voci con venti etichette scritte si legge parola per
 * parola. Con l'emoji davanti e il colore intorno si legge per forma: è lo
 * stesso motivo per cui imprese e artigiani hanno un colore nel Gantt.
 */
return new class extends Migration
{
    /** Lo stesso grigio-azzurro neutro delle anagrafiche. */
    private const COLORE_DEFAULT = '#4a7788';

    public function up(): void
    {
        Schema::create('etichette_da_fare', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();

            $table->string('nome', 40);

            // Un'emoji, non un file: nessun caricamento da gestire, nessun
            // percorso da cancellare, e si vede uguale ovunque — nell'elenco,
            // nella scheda esportata e in una notifica di testo.
            // Sedici caratteri perché le emoji composte (bandiere, sequenze con
            // ZWJ) ne occupano più d'uno.
            $table->string('icona', 16)->nullable();

            $table->string('colore', 7)->default(self::COLORE_DEFAULT);

            $table->timestamps();

            // Due «Telefonata» nella stessa organizzazione renderebbero il
            // filtro ambiguo: stessa regola delle mansioni.
            $table->unique(['organization_id', 'nome']);
        });

        // Più etichette per voce, e non una colonna sola: «telefonata» dice
        // come si fa una cosa, «urgente» quando va fatta, e sono due
        // informazioni che convivono. Con una colonna sola bisognerebbe
        // scegliere quale delle due tenere.
        Schema::create('etichette_cose_da_fare', function (Blueprint $table) {
            $table->foreignId('cosa_da_fare_id')->constrained('cose_da_fare')->cascadeOnDelete();
            $table->foreignId('etichetta_da_fare_id')->constrained('etichette_da_fare')->cascadeOnDelete();

            // Nessun id: la coppia è la riga. Eliminare un'etichetta la toglie
            // dalle voci che la portavano, che restano.
            $table->primary(['cosa_da_fare_id', 'etichetta_da_fare_id'], 'etichette_cose_da_fare_pk');
            $table->index('etichetta_da_fare_id', 'etichette_cose_da_fare_etichetta');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('etichette_cose_da_fare');
        Schema::dropIfExists('etichette_da_fare');
    }
};
