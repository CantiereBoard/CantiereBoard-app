<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gli inviti a un cantiere per le persone di un altro studio (docs/ospiti.md).
 *
 * Fra colleghi si condivide scegliendo dall'elenco, e la condivisione vale
 * subito. Una persona di un altro studio non sta in nessun elenco che chi
 * condivide possa vedere: la si invita scrivendo la sua email, e l'invito
 * resta in attesa finché non lo accetta.
 *
 * L'attesa serve a non dire a chi invita se quell'email ha un account. Se la
 * condivisione valesse subito, la persona comparirebbe fra i membri con il suo
 * nome, e scrivere un indirizzo dopo l'altro diventerebbe un modo di scoprire
 * chi usa il programma. Con l'invito chi condivide vede soltanto l'email che ha
 * scritto lui, «in attesa», che l'account esista o no.
 *
 * - `email` è salvata in minuscolo: è la chiave con cui la persona ritrova i
 *   suoi inviti;
 * - `capabilities` sono quelle che riceverà accettando, come sul pivot;
 * - uno solo per cantiere ed email: invitare di nuovo aggiorna le capacità.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cantiere_inviti', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cantiere_id')->constrained('cantieri')->cascadeOnDelete();
            $table->string('email');
            $table->json('capabilities')->nullable();
            $table->foreignId('invitato_da')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['cantiere_id', 'email']);
            $table->index('email');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cantiere_inviti');
    }
};
