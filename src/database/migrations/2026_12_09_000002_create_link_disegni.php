<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * I link in sola lettura a una tavola: chi li apre vede il disegno come ha
 * deciso chi l'ha condiviso — quale versione, quali livelli, quali fogli di
 * appunti, dove guardare — e può spostarsi e misurare, senza account e senza
 * poter cambiare niente.
 *
 * ## Un riferimento, non un'istantanea
 *
 * Il link serve a **seguire** la tavola: chi lo riceve deve vedere gli appunti
 * come sono adesso, e — se il link segue l'ultima versione — la revisione
 * appena caricata. Per questo i fogli sono **id di lucidi** e non copie dei
 * tratti: un foglio corretto si vede corretto, uno eliminato sparisce. Quello
 * che resta del link è la scelta di chi lo manda (versione, livelli,
 * inquadratura, quali fogli), e quella si cambia dall'elenco dei link.
 *
 * Il foglio di sessione non può entrarci: vive nel browser di chi l'ha
 * scritto. Per mandarlo lo si salva sul disegno.
 *
 * ## Il token è la chiave
 *
 * Non c'è password: chi ha il link entra, chi non ce l'ha non trova niente. Il
 * token è lungo apposta (vedi `LinkDisegno::nuovoToken`) e unico; revocare il
 * link è cancellare la riga.
 *
 * Niente file su disco: la riga se ne va da sola con il disegno, per foreign
 * key, e il disegno con il cantiere.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('link_disegni', function (Blueprint $table) {
            $table->id();
            $table->foreignId('disegno_id')->constrained('disegni')->cascadeOnDelete();

            // Chi l'ha creato può essere tolto dal sistema; il link che aveva
            // mandato all'impresa no, o smetterebbe di funzionare a sorpresa.
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->string('token', 64)->unique();

            // Per chi è: «Impresa Rossi», «Committente». Facoltativo, serve a
            // riconoscere il link nell'elenco quando si tratta di cambiarlo.
            $table->string('nome', 60)->nullable();

            // Il numero della versione da mostrare; null vuol dire «sempre
            // l'ultima», ed è quello che fa seguire le revisioni. Un numero e
            // non un id: la versione attuale sta sulla riga del disegno e
            // diventa una riga di `versioni_disegni` solo quando ne arriva una
            // nuova, e il numero è l'unica cosa che non cambia in quel passaggio.
            $table->unsignedInteger('versione')->nullable();

            // Livelli accesi e spenti, trasparenze, colori e il rettangolo
            // inquadrato. Accesi *e* spenti, e non solo gli uni: un livello che
            // il link non nomina — arrivato con una versione nuova — prende lo
            // stato che ha nel file.
            $table->json('stato');

            // Gli id dei fogli di appunti da mostrare.
            $table->json('lucidi');

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('link_disegni');
    }
};
