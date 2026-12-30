<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * I punti comuni fra le tavole: lo stesso spigolo, segnato sul DXF e sul PDF.
 *
 * Una foto sta su una tavola sola, nelle coordinate di quella. Con due o più
 * punti riconosciuti su tutte e due le tavole si ricava come si passa dall'una
 * all'altra, e la foto si può mostrare anche là (vedi `PuntiComuni`).
 *
 * - `riferimenti`: il pezzo di edificio che le tavole hanno in comune, di
 *   solito un piano. `note` dice a parole dov'è ogni punto («spigolo nord del
 *   vano scale»), perché chi lo segna sul PDF ritrovi quello del DXF.
 * - `riferimento_tavole`: dove cadono quei punti su una tavola. Ogni tavola si
 *   allinea al riferimento e non alle altre una per una: la terza tavola di un
 *   piano non chiede di rifare le prime due.
 *
 * `riquadro` serve alle tavole con più piani sullo stesso foglio: dice quale
 * zona è di questo riferimento. `versione` è quella della tavola su cui i
 * punti sono stati segnati: una revisione può averli spostati.
 *
 * Tutto se ne va in cascata con il cantiere e con la tavola: non ci sono file.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('riferimenti', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cantiere_id')->constrained('cantieri')->cascadeOnDelete();
            $table->string('nome', 120);
            $table->json('note')->nullable();
            $table->timestamps();
        });

        Schema::create('riferimento_tavole', function (Blueprint $table) {
            $table->id();
            $table->foreignId('riferimento_id')->constrained('riferimenti')->cascadeOnDelete();
            $table->foreignId('disegno_id')->constrained('disegni')->cascadeOnDelete();
            $table->json('punti');
            $table->json('riquadro')->nullable();
            $table->unsignedInteger('versione')->default(1);
            $table->timestamps();

            $table->unique(['riferimento_id', 'disegno_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('riferimento_tavole');
        Schema::dropIfExists('riferimenti');
    }
};
