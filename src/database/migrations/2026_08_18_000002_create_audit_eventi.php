<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Il registro delle attività, e l'ultima volta che ciascuno si è fatto vivo.
 *
 * Due cose diverse che rispondono a due domande diverse.
 *
 * `audit_eventi` risponde a «chi ha fatto cosa»: si registrano solo le
 * **scritture** — creazioni, modifiche, eliminazioni — più l'accesso. Le
 * letture no, e non è una scorciatoia: aprire una scheda genera una decina di
 * chiamate, e un registro che le contiene tutte cresce di un fattore cinquanta
 * per poi dire soltanto che qualcuno ha guardato qualcosa. Quello che serve
 * sapere di una lettura è *quando è successa l'ultima*, e per quello c'è la
 * seconda colonna.
 *
 * `users.ultima_attivita_il` risponde a «questa persona usa ancora il
 * gestionale». Non è la data dell'ultimo accesso: una sessione resta aperta per
 * settimane, e chi entra a gennaio e lavora fino a marzo risulterebbe fermo da
 * gennaio. Si aggiorna a ogni richiesta autenticata, letture comprese, ma con
 * una finestra di tolleranza — vedi il middleware — perché scrivere su `users`
 * a ogni chiamata trasformerebbe ogni lettura in una scrittura.
 *
 * L'isolamento fra organizzazioni è quello di sempre: `organization_id` con lo
 * scope globale, che un amministratore non attraversa e un superadmin sì. Non
 * serve nessun controllo in più nel controller.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_eventi', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();

            // L'autore può essere eliminato; il registro no, o si perderebbe
            // proprio la traccia di chi non c'è più — che è quella che si va a
            // cercare quando qualcosa non torna. Nome ed email restano scritti
            // qui accanto, congelati com'erano al momento del fatto.
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('utente_nome')->nullable();
            $table->string('utente_email')->nullable();

            // Il verbo, ricavato dal metodo HTTP: creato, modificato, eliminato,
            // accesso. Stringa e non enum per la stessa ragione dei ruoli: le
            // azioni sono destinate a crescere.
            $table->string('azione', 20)->index();

            // Su cosa: la prima risorsa del percorso e il primo id numerico.
            // «cantieri 12» dice già abbastanza per raggruppare, e il percorso
            // completo resta qui sotto per i casi in cui non basta.
            $table->string('risorsa', 60)->nullable()->index();
            $table->unsignedBigInteger('risorsa_id')->nullable();

            $table->string('metodo', 10);
            $table->string('percorso', 255);

            // Anche i tentativi respinti: un 403 su un cantiere altrui è
            // esattamente il genere di cosa per cui un registro esiste.
            $table->unsignedSmallInteger('esito');

            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();

            // Solo created_at: una riga di registro non si modifica mai, e una
            // colonna updated_at accanto sarebbe un invito a farlo.
            $table->timestamp('created_at')->nullable()->index();

            // Le due letture dell'elenco: tutto in ordine di tempo, e la storia
            // di una persona sola.
            $table->index(['organization_id', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('ultima_attivita_il')->nullable()->after('role')->index();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('ultima_attivita_il');
        });

        Schema::dropIfExists('audit_eventi');
    }
};
