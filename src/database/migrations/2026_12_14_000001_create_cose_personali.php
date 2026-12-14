<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le mie cose da fare: l'elenco personale di una persona, slegato dai
 * cantieri, e i collegamenti ai suoi elenchi di attività su Nextcloud o su
 * qualunque server CalDAV.
 *
 * ## Della persona, dentro il suo studio
 *
 * A differenza della giornata, che ha solo `user_id`, qui le tabelle portano
 * anche `organization_id` e il trait `BelongsToOrganization`: è la persona
 * che lavora in quello studio ad avere questo elenco. Lo scope dello studio
 * fa da seconda barriera dietro il filtro sull'utente che ogni query mette
 * comunque, e l'eliminazione di uno studio se le porta via per foreign key.
 * Quando l'utente cambia studio lo seguono: `SpostamentoUtente` riscrive
 * l'organizzazione, come per le segnalazioni.
 *
 * ## Le cose da fare dell'altra parte non si copiano qui
 *
 * Le attività di Nextcloud non hanno una tabella: si leggono dal server a
 * ogni apertura (con una cache di pochi minuti) e si scrivono là quando si
 * spuntano. Una copia locale andrebbe tenuta allineata in due direzioni, e il
 * giorno in cui le due copie dicono cose diverse non c'è modo di sapere quale
 * ha ragione. Qui si tiene solo **dove** stanno: il collegamento (server,
 * utente, password) e gli elenchi trovati là, con il colore e l'interruttore
 * per nasconderli.
 *
 * ## La password è un segreto
 *
 * Cifrata (cast `encrypted`), quindi `text`. Su Nextcloud è una password per
 * applicazione, che si revoca da sola senza toccare quella vera.
 *
 * Niente file.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cose_personali', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('titolo', 255);
            $table->text('note')->nullable();
            $table->date('scadenza')->nullable();
            // alta | media | bassa, come le cose da fare in studio; null se
            // non la si è data.
            $table->string('priorita', 10)->nullable();
            // Null finché è aperta: quando è stata fatta dice anche fino a
            // quando la si mostra fra le fatte.
            $table->timestamp('fatta_il')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'fatta_il']);
        });

        Schema::create('collegamenti_caldav', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('nome', 100);
            // L'indirizzo da cui si è partiti a cercare gli elenchi: serve a
            // ricercarli quando se ne aggiunge uno dall'altra parte.
            $table->string('url', 2000);
            $table->string('utente', 255);
            $table->text('password');
            $table->timestamp('letto_il')->nullable();
            $table->string('errore', 500)->nullable();
            $table->timestamps();

            $table->index('user_id');
        });

        Schema::create('liste_caldav', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('collegamento_caldav_id')->constrained('collegamenti_caldav')->cascadeOnDelete();
            // L'indirizzo assoluto della collezione CalDAV: le attività
            // stanno lì sotto, e niente fuori di lì si scrive.
            $table->string('url', 2000);
            $table->string('nome', 150);
            $table->string('colore', 7)->nullable();
            $table->boolean('attiva')->default(true);
            $table->string('errore', 500)->nullable();
            $table->timestamps();

            $table->index('collegamento_caldav_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('liste_caldav');
        Schema::dropIfExists('collegamenti_caldav');
        Schema::dropIfExists('cose_personali');
    }
};
