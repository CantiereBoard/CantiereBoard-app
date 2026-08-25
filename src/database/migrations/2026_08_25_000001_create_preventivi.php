<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * I preventivi a forfait di un cantiere.
 *
 * Un forfait è un accordo: «tutto l'impianto elettrico, 42.000 €», firmato con
 * un'impresa o con un artigiano. Da lì in poi le singole lavorazioni di quel
 * capitolo non hanno un prezzo proprio — sono *dentro* quella cifra — e
 * attribuirgliene uno significherebbe contare due volte lo stesso denaro.
 *
 * ## Perché una tabella e non un campo del cantiere
 *
 * Su un cantiere i forfait sono parecchi e non si sa quanti: uno all'impresa
 * principale, uno all'elettricista, uno al lattoniere. Ognuno ha il suo
 * fornitore, il suo importo e la sua data, e sono le stesse ragioni per cui le
 * pratiche edilizie sono righe e non campi.
 *
 * ## Perché il fornitore è polimorfo e obbligatorio
 *
 * Un preventivo senza chi lo ha fatto non è un preventivo: è un numero. Chi lo
 * ha fatto sta in una delle due anagrafiche — imprese o artigiani — e la
 * relazione usa gli stessi alias già registrati per le lavorazioni
 * (`impresa`, `artigiano`), così il menu di scelta è lo stesso elenco.
 *
 * ## Perché l'importo NON è nullable
 *
 * Al contrario di quello delle lavorazioni, dove «non lo so ancora» è una
 * risposta legittima. Qui la cifra *è* l'oggetto: un forfait di importo ignoto
 * non lega niente, e lascerebbe le lavorazioni collegate fuori da ogni totale
 * senza che nessuno se ne accorga.
 *
 * Non appartiene a nessun modulo. L'accordo economico è del cantiere: chi ha
 * solo la sicurezza deve poterlo leggere, e le lavorazioni che vi si agganciano
 * sono un uso di quel dato, non la sua ragione di esistere.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('preventivi', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cantiere_id')->constrained('cantieri')->cascadeOnDelete();

            // Impresa o artigiano, come per l'assegnatario di una lavorazione.
            // `morphs` e non `nullableMorphs`: vedi sopra.
            $table->morphs('fornitore');

            // Cosa comprende il forfait. È la cosa che si legge per prima
            // nell'elenco, e quella che si cerca quando si deve decidere a
            // quale preventivo agganciare una lavorazione.
            $table->string('oggetto');

            $table->decimal('importo', 12, 2);

            // Il numero o il protocollo con cui il preventivo gira via email.
            // Facoltativo: molti accordi di cantiere non ne hanno uno.
            $table->string('riferimento', 120)->nullable();

            // La data dell'offerta, non quella in cui si scrive la riga.
            $table->date('data')->nullable();

            $table->text('note')->nullable();
            $table->timestamps();

            $table->index(['cantiere_id', 'data']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('preventivi');
    }
};
