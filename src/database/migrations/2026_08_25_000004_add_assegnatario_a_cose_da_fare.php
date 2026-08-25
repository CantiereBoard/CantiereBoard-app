<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Una cosa da fare può avere un incaricato.
 *
 * ## Perché serve, in tutte e due le liste
 *
 * Finora l'elenco diceva chi l'aveva scritta e chi l'aveva chiusa, ma non chi
 * doveva farla: in uno studio con tre persone «qualcuno chiami l'impresa» è il
 * modo migliore perché non chiami nessuno. Vale anche in cantiere, dove le
 * etichette non servono: «rimettere il parapetto» va detto a qualcuno, e chi
 * passa di lì il giorno dopo deve sapere se è già di qualcun altro.
 *
 * ## Perché resta facoltativo
 *
 * Molte voci nascono senza destinatario — le si scrive per non dimenticarle, e
 * chi le farà si decide dopo. Obbligare a scegliere subito trasformerebbe un
 * appunto di due secondi in una decisione, e la lista si smetterebbe di
 * aggiornarla.
 *
 * ## Perché una colonna e non i destinatari dei promemoria
 *
 * Un promemoria si manda a più persone perché è un avviso; una cosa da fare ha
 * un responsabile, ed è proprio il punto: due incaricati sono zero incaricati.
 * Chi vuole avvisare in tanti scrive un promemoria, che è la funzione fatta
 * per quello.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cose_da_fare', function (Blueprint $table) {
            // `nullOnDelete` come per l'autore e per chi l'ha spuntata: un
            // utente che se ne va non porta via la voce, che resta senza
            // incaricato e torna disponibile per chiunque.
            $table->foreignId('assegnato_a')->nullable()->after('user_id')
                ->constrained('users')->nullOnDelete();

            // «Cosa devo fare io», la domanda per cui esiste la colonna: senza
            // indice sarebbe una scansione di tutte le voci di tutti i cantieri.
            $table->index(['assegnato_a', 'fatto_il'], 'cose_da_fare_incaricato');
        });
    }

    public function down(): void
    {
        Schema::table('cose_da_fare', function (Blueprint $table) {
            // Prima la foreign key, poi l'indice: MariaDB si appoggia a
            // quell'indice per fare rispettare il vincolo e rifiuta di
            // toglierlo finché il vincolo c'è (errore 1553).
            $table->dropForeign(['assegnato_a']);
            $table->dropIndex('cose_da_fare_incaricato');
            $table->dropColumn('assegnato_a');
        });
    }
};
