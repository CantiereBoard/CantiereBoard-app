<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * I tecnici: la terza anagrafica, accanto alle imprese e agli artigiani.
 *
 * Su un cantiere non ci sono solo quelli che posano i mattoni. Ci sono il
 * progettista, lo strutturista, il termotecnico, il geologo, il collaudatore,
 * il geometra che segue le pratiche — gente il cui lavoro sta quasi tutto prima
 * e intorno al cantiere, e che finora questo gestionale non sapeva nominare.
 * Venivano registrati come artigiani, che è il posto sbagliato: un artigiano ha
 * una mansione e una squadra, un tecnico ha un incarico e una firma.
 *
 * ## Interni ed esterni
 *
 * `user_id` è il collegamento con un utente del gestionale: i tecnici dello
 * studio sono colleghi che qui dentro hanno già un accesso, e senza quel legame
 * la stessa persona esisterebbe due volte senza che il programma lo sappia.
 * Resta nullo per gli esterni, che sono la maggior parte: il consulente delle
 * strutture un accesso non ce l'ha e non deve averlo per comparire in un
 * cronoprogramma.
 *
 * **Nome e cognome però ce li ha sempre**, anche quando il legame c'è. La
 * scheda dell'anagrafica dev'essere leggibile per conto suo — anche il giorno
 * che quell'utente viene disattivato — e leggere il nome ora da qui ora di là a
 * seconda del legame vorrebbe dire due fonti per la stessa riga.
 *
 * ## Quello che si porta dietro dalle altre anagrafiche
 *
 * Colore, archiviazione, tenant e condivisione sono gli stessi delle imprese e
 * degli artigiani, di proposito: un tecnico compare nelle stesse pagine e nelle
 * stesse barre di Gantt, e una terza anagrafica che si comporta in modo diverso
 * dalle altre due sarebbe solo una cosa in più da ricordare.
 */
return new class extends Migration
{
    /** Lo stesso grigio-azzurro neutro delle altre anagrafiche. */
    private const COLORE_DEFAULT = '#4a7788';

    public function up(): void
    {
        Schema::create('tecnici', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();

            // L'utente del gestionale che è questa persona, se lo è. Cancellare
            // l'utente non cancella il tecnico: le lavorazioni che gli sono
            // state assegnate restano, e restano di qualcuno con un nome.
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->string('nome');
            $table->string('cognome');
            // Di cosa si occupa: «progettista», «strutture», «pratiche
            // edilizie». Testo libero e non un elenco chiuso come le mansioni:
            // gli incarichi tecnici si chiamano in modi diversi da studio a
            // studio, e un elenco da amministrare sarebbe un attrito in più.
            $table->string('ruolo')->nullable();
            // Lo studio o la società per cui firma, quando non è una persona
            // che lavora in proprio.
            $table->string('studio')->nullable();
            $table->string('albo')->nullable();
            $table->string('partita_iva')->nullable();
            $table->string('codice_fiscale')->nullable();
            $table->string('indirizzo')->nullable();
            $table->string('comune')->nullable();
            $table->string('email')->nullable();
            $table->string('pec')->nullable();
            $table->string('telefono')->nullable();
            $table->text('note')->nullable();
            $table->string('colore', 7)->default(self::COLORE_DEFAULT);
            $table->timestamp('archiviato_il')->nullable();
            $table->timestamps();

            // Lo stesso utente non può essere due tecnici: sarebbe la stessa
            // persona due volte, con due colori e due incarichi. I nulli non si
            // ostacolano fra loro, quindi gli esterni non ne risentono.
            $table->unique(['organization_id', 'user_id']);
        });

        // Chi lavora su quale cantiere, con lo stesso corredo delle altre
        // associazioni: una descrizione breve del suo incarico **su questo
        // cantiere**, un colore che vince su quello dell'anagrafica e
        // l'interruttore di chi ha finito.
        Schema::create('cantiere_tecnico', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cantiere_id')->constrained('cantieri')->cascadeOnDelete();
            $table->foreignId('tecnico_id')->constrained('tecnici')->cascadeOnDelete();
            $table->string('descrizione', 50)->nullable();
            $table->string('colore', 7)->nullable();
            $table->boolean('attivo')->default(true);
            $table->timestamps();

            $table->unique(['cantiere_id', 'tecnico_id']);
        });

        // La condivisione, come per le altre anagrafiche: il nome della tabella
        // è quello che Laravel deriva da `Tecnico` e `User`.
        Schema::create('tecnico_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tecnico_id')->constrained('tecnici')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->enum('role', ['owner', 'member'])->default('member');
            $table->json('capabilities')->nullable();
            $table->timestamps();

            $table->unique(['tecnico_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tecnico_user');
        Schema::dropIfExists('cantiere_tecnico');
        Schema::dropIfExists('tecnici');
    }
};
