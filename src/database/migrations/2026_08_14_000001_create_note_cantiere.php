<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Note libere su un cantiere: il taccuino della commessa.
 *
 * Il cantiere ha già un campo `descrizione`, ma è un'altra cosa: quello
 * descrive *cos'è* il cantiere e si riscrive di rado. Qui finiscono le cose che
 * accadono — «il committente ha chiesto di spostare il ponteggio», «manca
 * ancora il POS della ditta X» — che si aggiungono in fondo, portano una data e
 * un nome, e si buttano quando non servono più.
 *
 * Per questo sono righe e non un campo di testo: un campo unico non saprebbe
 * dire chi ha scritto cosa e quando, e due persone che lo modificano insieme si
 * sovrascriverebbero a vicenda.
 *
 * Non appartengono a nessun modulo: una nota su un cantiere resta leggibile
 * anche a chi ha solo la sicurezza o solo il gantt.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('note_cantiere', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cantiere_id')->constrained('cantieri')->cascadeOnDelete();

            // L'autore può essere cancellato dal sistema; la sua nota no, o si
            // perderebbe pezzi di storia del cantiere. Resta senza firma.
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->text('testo');
            $table->timestamps();

            // L'elenco di un cantiere, dalla più recente.
            $table->index(['cantiere_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('note_cantiere');
    }
};
