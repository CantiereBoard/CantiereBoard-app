<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Modulo pianificazione: diagrammi di Gantt e lavorazioni.
 *
 * Nessuna di queste tabelle porta organization_id: sono tutte figlie di
 * `cantieri`, che è già isolato per tenant. Denormalizzare l'organizzazione qui
 * aggiungerebbe solo occasioni di disallineamento.
 *
 * Il diagramma si aggancia al cantiere, non a un "progetto" suo: il cantiere di
 * CantiereBoard è lo stesso oggetto che BuntGant chiamava progetto (vedi
 * docs/decisioni.md, D2). Le lavorazioni si assegnano alle imprese e agli
 * artigiani già anagrafati, tramite relazione polimorfa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gantt', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cantiere_id')->constrained('cantieri')->cascadeOnDelete();
            $table->string('nome');
            // Un cantiere può avere più diagrammi (es. fasi, lotti): questo
            // decide quali confluiscono nella vista calendario.
            $table->boolean('mostra_in_calendario')->default(true);
            $table->boolean('pubblico')->default(false);
            // Token non indovinabile del feed .ics e della vista pubblica.
            // Nullable: esiste solo da quando il diagramma viene reso pubblico.
            $table->string('token_pubblico', 36)->nullable()->unique();
            $table->timestamps();

            $table->index('cantiere_id');
        });

        Schema::create('lavorazioni', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gantt_id')->constrained('gantt')->cascadeOnDelete();

            // Sotto-lavorazione: un solo livello di annidamento, imposto
            // dall'applicazione (una sotto-lavorazione non può averne altre).
            // Eliminando la lavorazione padre spariscono anche le figlie.
            $table->foreignId('parent_id')->nullable()->constrained('lavorazioni')->cascadeOnDelete();

            // Impresa o artigiano incaricato, entrambi già in anagrafica.
            // BuntGant aveva un'unica tabella `companies`; qui le tabelle sono
            // due, quindi la relazione è polimorfa sugli alias già registrati
            // in AppServiceProvider ('impresa', 'artigiano').
            $table->nullableMorphs('assegnatario');

            $table->string('nome');

            // Date facoltative: una lavorazione senza date compare solo
            // nell'elenco, non nel diagramma né nel calendario, finché non
            // vengono impostate.
            $table->date('data_inizio')->nullable();
            $table->date('data_fine')->nullable();

            $table->unsignedTinyInteger('avanzamento')->default(0);
            $table->text('note')->nullable();

            // Le lavorazioni nascono NON confermate e sono disegnate in modo
            // diverso finché qualcuno non le conferma.
            $table->boolean('confermata')->default(false);

            // Ordine di visualizzazione nell'elenco, indipendente dalle date.
            $table->unsignedInteger('ordine')->default(0);

            $table->timestamps();

            $table->index(['gantt_id', 'ordine']);
        });

        // Invarianti che stanno meglio nel database che in un validatore:
        // valgono anche per gli aggiornamenti fatti da console o da script.
        // MariaDB applica i CHECK dalla 10.2.
        DB::statement(
            'ALTER TABLE lavorazioni ADD CONSTRAINT lavorazioni_date_appaiate '.
            'CHECK ((data_inizio IS NULL) = (data_fine IS NULL))'
        );
        DB::statement(
            'ALTER TABLE lavorazioni ADD CONSTRAINT lavorazioni_avanzamento '.
            'CHECK (avanzamento BETWEEN 0 AND 100)'
        );

        Schema::create('lavorazione_dipendenze', function (Blueprint $table) {
            $table->foreignId('lavorazione_id')->constrained('lavorazioni')->cascadeOnDelete();
            $table->foreignId('dipende_da_id')->constrained('lavorazioni')->cascadeOnDelete();

            // Molti-a-molti: una lavorazione può dipendere da più altre.
            $table->primary(['lavorazione_id', 'dipende_da_id']);
            $table->index('dipende_da_id');
        });

        DB::statement(
            'ALTER TABLE lavorazione_dipendenze ADD CONSTRAINT dipendenza_non_riflessiva '.
            'CHECK (lavorazione_id <> dipende_da_id)'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('lavorazione_dipendenze');
        Schema::dropIfExists('lavorazioni');
        Schema::dropIfExists('gantt');
    }
};
