<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Promemoria sulle lavorazioni e notifiche in-app.
 *
 * Un promemoria è l'intenzione ("avvisami il giorno tale"), una consegna è il
 * suo effetto su un singolo destinatario. Tenerle separate permette di sapere
 * chi ha già letto senza duplicare il promemoria per ogni persona, e di
 * spedire una volta sola anche quando i destinatari sono molti.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lavorazione_promemoria', function (Blueprint $table) {
            $table->id();

            // Un promemoria per lavorazione: più avvisi sulla stessa cosa sono
            // rumore, e l'interfaccia ne offre uno solo.
            $table->foreignId('lavorazione_id')->unique()->constrained('lavorazioni')->cascadeOnDelete();
            $table->foreignId('creato_da')->constrained('users')->cascadeOnDelete();

            $table->timestamp('notifica_il');
            $table->text('nota')->nullable();

            // La notifica in-app c'è sempre; l'email è un'aggiunta facoltativa.
            $table->boolean('via_email')->default(false);

            // A chi arriva: solo a chi l'ha impostato, oppure a tutti quelli
            // con cui il cantiere è condiviso.
            $table->enum('destinatari', ['autore', 'cantiere'])->default('autore');

            // Null = ancora da spedire. È anche il lucchetto che impedisce il
            // doppio invio quando il comando gira più volte in parallelo.
            $table->timestamp('inviato_il')->nullable();

            $table->timestamps();

            // L'indice che serve al dispatcher: "quali sono scaduti e non
            // ancora spediti". MariaDB non ha indici parziali, quindi entrambe
            // le colonne stanno nell'indice.
            $table->index(['inviato_il', 'notifica_il']);
        });

        Schema::create('promemoria_consegne', function (Blueprint $table) {
            $table->id();
            $table->foreignId('promemoria_id')->constrained('lavorazione_promemoria')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('letto_il')->nullable();
            $table->timestamps();

            // Una consegna per destinatario e promemoria.
            $table->unique(['promemoria_id', 'user_id']);
            // L'indice della campanella: le non lette di un utente.
            $table->index(['user_id', 'letto_il']);
        });

        Schema::table('users', function (Blueprint $table) {
            // Canale ntfy personale: se valorizzato, ogni notifica in-app viene
            // rilanciata anche lì. Funziona con topic pubblici e protetti.
            $table->string('ntfy_url')->nullable();
            // Con username -> HTTP Basic; senza, il segreto è un access token
            // (Bearer). Vedi App\Services\Ntfy.
            $table->string('ntfy_username')->nullable();
            // TEXT e non VARCHAR: il valore è cifrato a riposo dal cast
            // 'encrypted' e il cifrato è molto più lungo dell'originale.
            $table->text('ntfy_password')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['ntfy_url', 'ntfy_username', 'ntfy_password']);
        });

        Schema::dropIfExists('promemoria_consegne');
        Schema::dropIfExists('lavorazione_promemoria');
    }
};
