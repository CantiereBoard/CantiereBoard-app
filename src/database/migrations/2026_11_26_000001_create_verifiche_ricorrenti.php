<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le verifiche ricorrenti della sicurezza: quello che il CSE controlla a ogni
 * sopralluogo — il differenziale del quadro di cantiere, il parapetto del
 * ponteggio, l'estintore — e l'esito di ciascuna nei verbali.
 *
 * ## L'elenco è del cantiere, l'esito è del verbale
 *
 * Ogni cantiere ha le sue: si scrivono una volta nella linguetta Sicurezza e si
 * ritrovano in ogni verbale di sopralluogo. L'esito invece si dà **solo** nel
 * verbale, perché è lì che si dice cosa si è visto e quando: un esito fuori da
 * un verbale non avrebbe né una data né un documento che lo provi.
 *
 * ## Nel verbale una copia, come per i punti dalle note
 *
 * `esiti_verifiche_verbale` tiene il testo della verifica com'era: correggerne
 * o toglierne una dall'elenco del cantiere non deve cambiare un verbale già
 * inviato. `verifica_id` resta accanto, con `nullOnDelete`, per sapere a quale
 * riga dell'elenco corrisponde. Si salvano solo le verifiche su cui si è detto
 * qualcosa: esito e commento sono entrambi facoltativi, e una riga vuota non
 * finisce nel verbale.
 *
 * Niente file: le righe se ne vanno con il cantiere per foreign key, e si
 * spostano con lui quando chi lo possiede cambia studio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('verifiche_cantiere', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cantiere_id')->constrained('cantieri')->cascadeOnDelete();
            $table->string('descrizione', 500);
            $table->unsignedSmallInteger('ordine')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['cantiere_id', 'ordine']);
        });

        Schema::create('esiti_verifiche_verbale', function (Blueprint $table) {
            $table->id();
            $table->foreignId('verbale_id')->constrained('verbali')->cascadeOnDelete();
            $table->foreignId('verifica_id')->nullable()->constrained('verifiche_cantiere')->nullOnDelete();
            $table->unsignedSmallInteger('ordine')->default(0);
            // La verifica com'era scritta quando il verbale l'ha registrata.
            $table->string('descrizione', 500);
            // 'positivo', 'negativo' o null: non dato.
            $table->string('esito', 10)->nullable();
            $table->text('commento')->nullable();
            $table->timestamps();

            $table->index(['verbale_id', 'ordine']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('esiti_verifiche_verbale');
        Schema::dropIfExists('verifiche_cantiere');
    }
};
