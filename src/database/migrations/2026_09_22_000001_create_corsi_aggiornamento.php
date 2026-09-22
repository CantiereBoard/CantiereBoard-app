<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * I corsi di aggiornamento del coordinatore per la sicurezza, e gli avvisi già
 * mandati sulle loro scadenze.
 *
 * Sono della **persona**, non dello studio: niente `organization_id`, solo
 * `user_id`. L'abilitazione e i crediti sono titoli di chi ha frequentato, e se
 * l'utente cambia organizzazione se li porta dietro senza che lo spostamento
 * debba saperlo — le righe seguono la chiave. Per la stessa ragione eliminare
 * l'utente se li porta via (i file li cancella `User::booted()`).
 *
 * L'abilitazione sta nella stessa tabella dei corsi, con `tipo` a
 * `abilitazione`: è il primo corso della serie e per i suoi cinque anni vale
 * l'intera quota (vedi CreditiAggiornamento). Una tabella a parte per una riga
 * sola avrebbe voluto dire due elenchi da rimettere insieme ogni volta che si
 * fa il conto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('corsi_aggiornamento', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->string('tipo', 20)->default('aggiornamento');
            $table->string('titolo')->nullable();
            $table->string('ente');

            // La data dell'attestato: è da lì che partono i cinque anni.
            $table->date('data');

            // Con il decimale: i seminari da due ore e mezza esistono, e
            // arrotondarli vorrebbe dire regalare o togliere mezz'ora.
            $table->decimal('crediti', 5, 1);

            $table->string('attestato_path')->nullable();
            $table->string('attestato_nome')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'data']);
        });

        // Un avviso per soglia e per data di scopertura: è quello che impedisce
        // al comando quotidiano di ripetere ogni mattina la stessa cosa. Se un
        // corso nuovo sposta la scopertura più in là la data cambia, e gli
        // avvisi ripartono da capo per la scadenza nuova.
        Schema::create('avvisi_aggiornamento', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('scoperto_il');
            $table->unsignedSmallInteger('giorni_prima');
            $table->timestamp('inviato_il')->useCurrent();

            $table->unique(['user_id', 'scoperto_il', 'giorni_prima']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('avvisi_aggiornamento');
        Schema::dropIfExists('corsi_aggiornamento');
    }
};
