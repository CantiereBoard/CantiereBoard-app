<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * I contatti utili di un cantiere: chi c'entra senza lavorarci.
 *
 * L'amministratore del condominio, il custode che apre il cancello, l'ufficio
 * tecnico del Comune, il vicino con cui si è concordato il passaggio, il
 * fornitore della gru. Sono numeri che oggi stanno su un foglietto o nella
 * rubrica del telefono di una persona sola, e che servono proprio quando quella
 * persona non c'è.
 *
 * ## Due specie nella stessa tabella
 *
 * Un contatto o **punta a un'anagrafica** già registrata — un'impresa, un
 * artigiano, un tecnico che su questo cantiere non lavora ma serve sentire — o
 * **si scrive a mano**, con i suoi dati addosso.
 *
 * I dati scritti a mano restano **del cantiere e di nessun altro**: non entrano
 * nell'anagrafica dello studio, e questo è il punto della funzione. Un'anagrafica
 * si tiene in ordine perché è condivisa fra tutte le commesse; il custode del
 * cantiere di via Tuscolana lì dentro non ci va, e metterlo vorrebbe dire
 * sporcare l'elenco che tutti gli altri devono poter cercare.
 *
 * Una riga sola e non due tabelle: la forma è la stessa — chi è, che ruolo ha
 * qui, come lo si chiama, una nota — e quello che cambia è soltanto da dove
 * arrivano i recapiti.
 *
 * ## Il ruolo e la nota
 *
 * `ruolo` è cosa c'entra **con questo cantiere** («amministratore di
 * condominio», «custode», «ufficio tecnico»), e non il mestiere: lo stesso
 * nome su un altro cantiere può entrarci per un'altra ragione.
 *
 * `nota` è il campo che in cantiere serve più di tutti e che un'anagrafica non
 * ha dove mettere: «risponde solo il mattino», «chiedere di Luisa», «le chiavi
 * le tiene lui».
 *
 * Non sono pubblici: la pagina a token espone lo stato documentale, non la
 * rubrica di chi lavora al cantiere.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contatti_cantiere', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cantiere_id')->constrained('cantieri')->cascadeOnDelete();

            // Il collegamento all'anagrafica, quando il contatto è uno già
            // registrato. Nullable entrambi: l'altra specie non ne ha uno.
            // Nessuna foreign key, perché è polimorfa — la coerenza la tiene il
            // controller, come per i documenti e le lavorazioni.
            $table->string('anagrafica_type', 20)->nullable();
            $table->unsignedBigInteger('anagrafica_id')->nullable();

            $table->string('ruolo', 120)->nullable();

            // I dati di chi è scritto a mano. Sono quelli di un'anagrafica
            // perché un contatto utile può benissimo essere una ditta con
            // partita IVA, e scoprire a metà che non c'è dove scriverla
            // significa tornare al foglietto.
            $table->string('ragione_sociale')->nullable();
            $table->string('nome', 120)->nullable();
            $table->string('cognome', 120)->nullable();
            $table->string('telefono', 60)->nullable();
            $table->string('email')->nullable();
            $table->string('pec')->nullable();
            $table->string('partita_iva', 30)->nullable();
            $table->string('codice_fiscale', 30)->nullable();
            $table->string('indirizzo')->nullable();
            $table->string('comune', 120)->nullable();

            $table->text('nota')->nullable();
            $table->timestamps();

            $table->index(['cantiere_id', 'id']);
            $table->index(['anagrafica_type', 'anagrafica_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contatti_cantiere');
    }
};
