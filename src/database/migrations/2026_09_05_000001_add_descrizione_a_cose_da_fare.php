<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Una cosa da fare può avere una descrizione, oltre alla riga che la nomina.
 *
 * ## Perché non basta il testo che c'è già
 *
 * `testo` è **il titolo della voce**: sta su una riga sola, è quello che si
 * legge scorrendo l'elenco, ed è per quello che è limitato a 500 caratteri.
 * «Rimettere il parapetto al secondo piano» dice cosa fare; non dice che il
 * ponteggio va spostato prima, che il materiale è già in cantiere e che
 * l'impresa ha chiesto di farlo di lunedì.
 *
 * Finora quel di più finiva in due posti sbagliati. Dentro al titolo, che
 * diventava un paragrafo e rendeva l'elenco illeggibile. Oppure in un commento,
 * che però è un'altra cosa: i commenti sono la **storia** della voce — un
 * sopralluogo scopre il problema, quello dopo dice a che punto è — e mettere le
 * istruzioni nel primo commento le fa scivolare via man mano che la discussione
 * cresce.
 *
 * ## Su tutte e due le liste
 *
 * In cantiere serve per le istruzioni sul posto, in studio per il contesto di
 * una pratica. È l'unica cosa che le due liste condividono senza distinzioni,
 * e non c'è ragione di darla a una sola.
 *
 * ## Perché `text` e non una stringa
 *
 * Non è una riga: è un paragrafo, con i suoi a capo. Un limite di lunghezza c'è
 * comunque — lo mette la validazione a 5000 caratteri, come le note — ma nel
 * database non serve stringere: una colonna corta si scopre stretta il giorno
 * in cui qualcuno incolla mezza mail dentro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cose_da_fare', function (Blueprint $table) {
            // Subito dopo il titolo, che è la riga di cui è il seguito.
            $table->text('descrizione')->nullable()->after('testo');
        });
    }

    public function down(): void
    {
        Schema::table('cose_da_fare', function (Blueprint $table) {
            $table->dropColumn('descrizione');
        });
    }
};
