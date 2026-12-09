<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le telefonate della giornata: chi chiamare, e se si vuole a che ora.
 *
 * ## Perché una tabella e non un tipo di impegno
 *
 * Un impegno occupa un tratto del foglio, dalle alle; una telefonata no: dura
 * cinque minuti e spesso un'ora non ce l'ha affatto — «richiamare il
 * geometra» si fa quando capita, fra un impegno e l'altro. Messa fra gli
 * impegni avrebbe voluto `ora_inizio` e `ora_fine` facoltative, e ogni
 * calcolo del foglio (colonne, primo posto libero, finestra delle ore) a
 * scartarla. Qui l'ora è una sola, facoltativa, e la telefonata porta quello
 * che a un impegno non serve: il numero.
 *
 * ## Di una persona, come gli impegni
 *
 * Solo `user_id`, nessun `organization_id`: vale quanto scritto in
 * `create_giornata`. `cantiere_id` è una foreign key con `nullOnDelete`, per
 * le telefonate prese da una cosa da fare di un cantiere.
 *
 * Niente file.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telefonate_giornata', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('data');
            $table->time('ora')->nullable();
            $table->string('chi', 255);
            $table->string('numero', 40)->nullable();
            $table->text('note')->nullable();
            $table->foreignId('cantiere_id')->nullable()->constrained('cantieri')->nullOnDelete();
            $table->boolean('fatto')->default(false);
            $table->timestamps();

            $table->index(['user_id', 'data']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telefonate_giornata');
    }
};
