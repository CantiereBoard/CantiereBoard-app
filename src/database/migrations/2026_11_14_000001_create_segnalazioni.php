<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Le segnalazioni degli utenti: difetti, proposte, domande.
 *
 * Si gestiscono in Redmine, ma nascono qui e qui restano. La riga esiste prima
 * del ticket — se Redmine non risponde, la segnalazione aspetta e riparte — e
 * dopo ne ricorda lo stato, perché chi ha segnalato lo legge dalla sezione
 * segnalazioni senza un account Redmine.
 *
 * `risposte` sono le note pubbliche scritte in Redmine, già mandate per mail:
 * si tengono per poterle rileggere, e `ultima_nota_id` dice fin dove si è
 * arrivati, così una nota non parte due volte.
 *
 * Della persona e dello studio: `user_id` non cancella la segnalazione quando
 * l'utente se ne va — il ticket in Redmine resta, e la riga ne è il gemello.
 *
 * ## Il modulo si accende per tutti
 *
 * A ogni studio e a ogni utente già esistenti, come aveva fatto la migrazione
 * dei moduli con la sicurezza. Un modulo nuovo di solito aspetta che qualcuno
 * lo conceda, ma questo serve a dire «non funziona»: lasciarlo spento finché
 * un amministratore non passa utente per utente vuol dire non sentire niente
 * proprio da chi ha il problema. Chi non lo vuole lo spegne dopo; i tenant e
 * gli utenti nuovi lo ricevono come gli altri moduli.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('segnalazioni', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('tipo', 20);
            $table->string('titolo');
            $table->text('descrizione');
            // Dove si trovava chi ha segnalato: pagina, cantiere, browser.
            $table->json('contesto')->nullable();
            // L'immagine allegata, finché non è partita: poi sta in Redmine e
            // qui si cancella.
            $table->string('immagine_path')->nullable();

            // Il ticket: id e stato come li chiama Redmine, più lo stato
            // ridotto che serve all'interfaccia (vedi Segnalazione::STATI).
            $table->unsignedInteger('ticket_id')->nullable()->index();
            $table->string('stato', 20)->default('in_attesa');
            $table->string('stato_ticket', 60)->nullable();
            $table->unsignedInteger('stato_iniziale_id')->nullable();
            $table->json('risposte')->nullable();
            $table->unsignedInteger('ultima_nota_id')->nullable();
            // L'`updated_on` del ticket all'ultima lettura: le note si
            // rileggono solo dei ticket cambiati da allora.
            $table->string('ticket_aggiornato_il', 40)->nullable();

            $table->timestamp('inviata_il')->nullable();
            $table->unsignedSmallInteger('tentativi')->default(0);
            $table->string('errore')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'user_id']);
        });

        $adesso = now();

        DB::table('module_organization')->insertOrIgnore(
            DB::table('organizations')->pluck('id')->map(fn ($id) => [
                'organization_id' => $id, 'module' => 'segnalazioni', 'attivo' => true,
                'created_at' => $adesso, 'updated_at' => $adesso,
            ])->all()
        );

        DB::table('module_user')->insertOrIgnore(
            DB::table('users')->pluck('id')->map(fn ($id) => [
                'user_id' => $id, 'module' => 'segnalazioni', 'attivo' => true,
                'created_at' => $adesso, 'updated_at' => $adesso,
            ])->all()
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('segnalazioni');
        DB::table('module_user')->where('module', 'segnalazioni')->delete();
        DB::table('module_organization')->where('module', 'segnalazioni')->delete();
    }
};
