<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cose da fare su un cantiere: il promemoria pratico, con la spunta.
 *
 * Non sono le note e non sono i promemoria delle lavorazioni. Una **nota**
 * racconta cos'è successo e resta lì; un **promemoria** è legato a una
 * lavorazione e scatta a una data; una **cosa da fare** è un lavoro aperto che
 * si chiude spuntandolo — «chiedere il DURC a Rossi», «rimettere il parapetto
 * al secondo piano».
 *
 * ## Perché una data e non un flag
 *
 * `fatto_il` invece di `fatto`: «quando è stato sistemato quel parapetto?» è
 * una domanda che su un cantiere arriva, e la risposta costa la stessa colonna.
 * Insieme a `fatto_da` dice anche chi l'ha chiusa, che in una lista condivisa è
 * la metà utile dell'informazione.
 *
 * ## La foto
 *
 * Una sola per voce, e non è un limite subìto: la foto qui serve a mostrare
 * *quella* cosa — il parapetto mancante, il documento da ritirare. Una galleria
 * per voce sarebbe un'altra funzione, e chi ne ha bisogno carica i documenti.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cose_da_fare', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cantiere_id')->constrained('cantieri')->cascadeOnDelete();

            // Chi l'ha scritta e chi l'ha spuntata possono essere cancellati dal
            // sistema; la voce no, o si perderebbe un pezzo di storia del
            // cantiere. Restano senza firma.
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('fatto_da')->nullable()->constrained('users')->nullOnDelete();

            $table->string('testo', 500);
            $table->timestamp('fatto_il')->nullable();

            // Percorso sul disco `public`, come i documenti. Il nome originale
            // serve solo a restituire un file sensato quando lo si scarica.
            $table->string('foto_path')->nullable();
            $table->string('foto_nome')->nullable();

            $table->timestamps();

            // L'elenco di un cantiere, separato fra aperte e chiuse.
            $table->index(['cantiere_id', 'fatto_il']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cose_da_fare');
    }
};
