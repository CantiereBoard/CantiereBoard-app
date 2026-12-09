<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * I link in sola lettura a una tavola: chi li apre vede il disegno come lo
 * vedeva chi l'ha condiviso — livelli, inquadratura e appunti accesi — e può
 * spostarsi e misurare, senza account e senza poter cambiare niente.
 *
 * ## Un'istantanea, non un riferimento
 *
 * Lo stato si **copia** nella riga al momento della condivisione: quello che
 * si manda è «guarda questo», e deve restare questo anche se domani qualcuno
 * accende un livello o ritocca un foglio di appunti. Copiare è anche l'unico
 * modo di portarsi dietro il foglio di sessione, che vive nel browser di chi
 * l'ha scritto e sul server non c'è.
 *
 * Per questo `fogli` contiene i tratti veri e propri, nella stessa forma di
 * `lucidi.tratti` (coordinate del disegno), e non gli id dei lucidi.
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
            // riconoscere il link nell'elenco quando si tratta di revocarlo.
            $table->string('nome', 60)->nullable();

            // Livelli accesi, trasparenze, colori e il rettangolo inquadrato:
            // la stessa forma di un gruppo di livelli più un'inquadratura.
            $table->json('stato');

            // I fogli di appunti accesi: [{ nome, tratti }].
            $table->json('fogli');

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('link_disegni');
    }
};
