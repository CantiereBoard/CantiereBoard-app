<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gli appunti presi a mano sopra una tavola: il lucido.
 *
 * È il foglio di carta da spolvero che si mette sopra il disegno e su cui si
 * segna quello che non sta nel disegno — «qui il muro è già stato demolito»,
 * «questa quota non torna», «il cavedio passa di là». La tavola sotto non si
 * tocca: il disegno resta quello che ha mandato il progettista, e chi disegna
 * continua a farlo nel proprio programma (vedi [D43](../../docs/decisioni.md)).
 *
 * **Più fogli con un nome, non un foglio solo.** Un sopralluogo è una cosa, le
 * varianti chieste dal committente un'altra: su un foglio unico si
 * sovrapporrebbero fino a non leggersi più, e non ci sarebbe modo di mostrarne
 * uno solo. Con un nome sopra si accendono e si spengono uno per uno, come i
 * livelli — sovrapporne due è una scelta di chi guarda.
 *
 * **I tratti stanno in coordinate del disegno**, assolute, come le
 * inquadrature: il visualizzatore lavora su coordinate traslate vicino allo
 * zero per non perdere precisione sui numeri grandi, ma quella traslazione
 * dipende dal file. Uno spessore in unità del disegno e non in pixel serve
 * invece a far sì che il tratto stia al disegno come ci stava quando è stato
 * tracciato: ingrandendo cresce con lui, come l'inchiostro su un foglio vero.
 *
 * Non si eredita da un'altra tavola, al contrario di gruppi e inquadrature:
 * quelli sono il modo di guardare un disegno e su una revisione nuova valgono
 * ancora, un appunto invece riguarda *quel* disegno e portarlo su un altro
 * vorrebbe dire attribuire a qualcuno una frase che non ha detto lì.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lucidi', function (Blueprint $table) {
            $table->id();
            $table->foreignId('disegno_id')->constrained('disegni')->cascadeOnDelete();

            // L'autore può essere cancellato dal sistema; i suoi appunti no, o
            // si perderebbe un pezzo di quello che è successo sul cantiere.
            // Restano senza firma, come i disegni e le note.
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->string('nome', 60);

            // I tratti: [{ colore, spessore, punti: [x, y, x, y, …] }].
            //
            // Un JSON e non una tabella di punti perché non si interroga mai un
            // tratto per conto suo — si legge il foglio intero e si disegna — e
            // una pianta annotata per mezz'ora sono decine di migliaia di
            // punti, cioè decine di migliaia di righe che nessuno cercherà mai.
            $table->json('tratti');

            $table->timestamps();

            // Due fogli con lo stesso nome sarebbero indistinguibili proprio
            // nell'elenco in cui si sceglie quale accendere.
            $table->unique(['disegno_id', 'nome']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lucidi');
    }
};
