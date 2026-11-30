<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La mia giornata: gli impegni del foglio di agenda e i calendari personali a
 * cui ci si iscrive.
 *
 * ## Di una persona, non dello studio
 *
 * Le due tabelle hanno solo `user_id`, come i corsi di aggiornamento: un
 * impegno è di chi l'ha messo in agenda, e nessun collega lo vede. Per questo
 * non c'è `organization_id` e non serve lo scope dell'organizzazione: ogni
 * query parte dall'utente. Quando l'utente cambia studio la sua giornata lo
 * segue da sola (vedi SpostamentoUtente).
 *
 * ## Da dove viene un impegno
 *
 * `origine` e `origine_id` dicono da cosa è nato — una cosa da fare, un
 * documento in scadenza, un promemoria — senza foreign key: la cosa da fare
 * può essere chiusa o cancellata, e l'impegno di stamattina resta lo stesso.
 * È un appunto di come è nato, non un legame. `cantiere_id` invece è una
 * foreign key vera, con `nullOnDelete`: un cantiere eliminato non si porta via
 * l'agenda di nessuno.
 *
 * ## L'indirizzo dei calendari è un segreto
 *
 * L'indirizzo iCal privato di Google o di Outlook dà accesso in lettura a tutto
 * il calendario a chiunque lo conosca: si salva cifrato (cast `encrypted`), e
 * per questo è un `text` — il testo cifrato è molto più lungo dell'indirizzo.
 *
 * Niente file: le righe se ne vanno con l'utente per foreign key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('impegni_giornata', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('data');
            $table->time('ora_inizio');
            $table->time('ora_fine');
            $table->string('titolo', 255);
            $table->text('note')->nullable();
            // manuale | cosa_da_fare | documento | promemoria | lavorazione |
            // aggiornamento | evento
            $table->string('origine', 20)->default('manuale');
            $table->unsignedBigInteger('origine_id')->nullable();
            $table->foreignId('cantiere_id')->nullable()->constrained('cantieri')->nullOnDelete();
            $table->boolean('fatto')->default(false);
            $table->timestamps();

            $table->index(['user_id', 'data']);
        });

        Schema::create('calendari_personali', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('nome', 100);
            $table->text('url');
            $table->string('colore', 7)->default('#7c4dbd');
            $table->boolean('attivo')->default(true);
            // L'ultima lettura riuscita e l'ultimo errore: chi guarda le
            // impostazioni deve sapere se il calendario arriva davvero.
            $table->timestamp('letto_il')->nullable();
            $table->string('errore', 500)->nullable();
            $table->timestamps();

            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendari_personali');
        Schema::dropIfExists('impegni_giornata');
    }
};
