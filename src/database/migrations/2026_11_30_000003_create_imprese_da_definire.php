<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le imprese che il programma dei lavori prevede ma che non sono ancora state
 * scelte: «l'impresa degli scavi», «il serramentista».
 *
 * Stanno sul **cantiere** e non nella rubrica: non sono contatti, sono un nome
 * provvisorio con un colore, e non hanno senso fuori dalla commessa che le
 * ipotizza. Sul cantiere e non sul singolo diagramma perché lo scenario
 * alternativo e la copia di un programma devono parlare della stessa impresa,
 * con lo stesso colore — e perché l'annullamento del Gantt rimette righe che
 * puntano a loro, che quindi non devono sparire con un diagramma.
 *
 * Il nome è unico nel cantiere: è l'impresa stessa, e due righe «Scavi» con due
 * colori diversi sarebbero proprio l'errore che l'autocompletamento evita. Il
 * confronto lo fa la collation, che non distingue le maiuscole.
 *
 * L'interruttore sta sul diagramma: è lì che si decide se il programma si
 * scrive con le imprese vere soltanto o anche con quelle ancora da trovare.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('imprese_da_definire', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cantiere_id')->constrained('cantieri')->cascadeOnDelete();
            $table->string('nome');
            $table->string('colore', 7);
            $table->timestamps();

            $table->unique(['cantiere_id', 'nome']);
        });

        Schema::table('gantt', function (Blueprint $table) {
            $table->boolean('imprese_da_definire')->default(false)->after('mostra_in_calendario');
        });
    }

    public function down(): void
    {
        Schema::table('gantt', function (Blueprint $table) {
            $table->dropColumn('imprese_da_definire');
        });

        Schema::dropIfExists('imprese_da_definire');
    }
};
