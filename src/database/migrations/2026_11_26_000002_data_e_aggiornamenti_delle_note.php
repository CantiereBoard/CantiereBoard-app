<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Le note di cantiere hanno una data scelta da chi scrive, e degli aggiornamenti.
 *
 * ## La data
 *
 * Finora la data di una nota era quella in cui la si salvava. Ma il rilievo
 * fatto venerdì si ricopia in ufficio il lunedì, e la telefonata del
 * committente si annota la sera: la data che conta è quella del fatto, non
 * quella della tastiera. `created_at` resta, e dice quando è stata scritta;
 * `data` dice a quando si riferisce, e su quella si ordina.
 *
 * Le note che ci sono già prendono il giorno in cui sono state scritte: è
 * l'unica data che di loro si conosca.
 *
 * ## Gli aggiornamenti
 *
 * Una nota non si modifica (vedi `NotaCantiere`), ma le cose che racconta vanno
 * avanti: «manca il POS della ditta X» il giorno dopo diventa «il POS è
 * arrivato, va firmato». Scriverlo in una nota nuova separa il seguito dal suo
 * inizio, e chi rilegge deve rimetterli insieme. Gli aggiornamenti stanno sotto
 * la nota, ciascuno con la sua data e la sua firma, e come la nota si
 * aggiungono e si eliminano ma non si riscrivono.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('note_cantiere', function (Blueprint $table) {
            $table->date('data')->nullable()->after('testo');
        });

        DB::table('note_cantiere')->update(['data' => DB::raw('DATE(created_at)')]);

        Schema::table('note_cantiere', function (Blueprint $table) {
            $table->date('data')->nullable(false)->change();
            $table->index(['cantiere_id', 'data']);
        });

        Schema::create('aggiornamenti_nota', function (Blueprint $table) {
            $table->id();
            $table->foreignId('nota_cantiere_id')->constrained('note_cantiere')->cascadeOnDelete();

            // Come per la nota: l'autore può andarsene, l'aggiornamento resta.
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->text('testo');
            $table->date('data');
            $table->timestamps();

            $table->index(['nota_cantiere_id', 'data']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('aggiornamenti_nota');

        Schema::table('note_cantiere', function (Blueprint $table) {
            $table->dropIndex(['cantiere_id', 'data']);
            $table->dropColumn('data');
        });
    }
};
