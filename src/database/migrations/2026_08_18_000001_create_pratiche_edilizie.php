<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le pratiche edilizie di un cantiere: il suo fascicolo amministrativo.
 *
 * Un cantiere non nasce da un solo titolo. Comincia con una CILA o un permesso
 * di costruire, poi arriva una variante, poi la comunicazione di fine lavori,
 * poi l'agibilità — e su un intervento lungo se ne accumulano parecchie, ognuna
 * con la propria data e i propri numeri di protocollo. Sono righe e non campi
 * del cantiere proprio per questo: quante saranno non si sa in anticipo.
 *
 * Due protocolli e non uno perché la stessa pratica ne prende due strade
 * diverse: il Comune protocolla l'atto edilizio, il SUAP quello che passa dallo
 * sportello unico per le attività produttive. Spesso c'è solo il primo,
 * qualche volta tutti e due, e tenerli in un campo unico obbligherebbe a
 * scrivere «Comune 1234 / SUAP 5678» in un testo libero che poi non si può
 * cercare.
 *
 * `tipo` è una stringa e non un enum: l'elenco dei titoli edilizi cambia con la
 * normativa e varia da regione a regione, e un enum costringerebbe a una
 * migration ogni volta che un ufficio inventa una sigla. L'interfaccia
 * suggerisce i tipi ricorrenti senza impedire gli altri.
 *
 * Non appartiene a nessun modulo: il fascicolo amministrativo è del cantiere,
 * e resta leggibile anche a chi ha solo la sicurezza o solo il gantt.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pratiche_edilizie', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cantiere_id')->constrained('cantieri')->cascadeOnDelete();

            $table->string('tipo', 120);

            // La data dell'atto, non quella in cui si scrive la riga: è l'unica
            // che conta per rimettere in fila il fascicolo, e quasi sempre si
            // inserisce a cose fatte.
            $table->date('data');

            // Nullable entrambi, e non a caso: il protocollo arriva dall'ufficio
            // giorni dopo il deposito. Obbligarlo alla creazione vorrebbe dire
            // non poter registrare la pratica finché non torna il numero, cioe'
            // proprio nel momento in cui serve annotarla.
            $table->string('protocollo_comune', 120)->nullable();
            $table->string('protocollo_suap', 120)->nullable();

            $table->text('descrizione')->nullable();
            $table->timestamps();

            // L'ordine con cui si legge il fascicolo.
            $table->index(['cantiere_id', 'data']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pratiche_edilizie');
    }
};
