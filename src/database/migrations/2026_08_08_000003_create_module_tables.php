<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Abilitazione dei moduli su due livelli.
 *
 * - module_organization = cosa il tenant ha diritto di usare (nel SaaS lo
 *   decide il piano commerciale, nel self-hosted è tutto attivo);
 * - module_user = cosa l'amministratore concede al singolo utente, entro i
 *   limiti del livello precedente.
 *
 * Un modulo è utilizzabile solo se entrambi i livelli lo consentono, così un
 * downgrade di piano chiude l'accesso a tutti senza dover toccare gli utenti
 * uno per uno.
 *
 * La chiave del modulo è una stringa e non una FK a una tabella `modules`:
 * l'elenco dei moduli esistenti è determinato dal codice presente
 * (src/config/modules.php), non dal database. Una tabella di registro potrebbe
 * andare fuori sincrono con il codice distribuito.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('module_organization', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('module', 50);
            $table->boolean('attivo')->default(true);
            // Scadenza dell'abbonamento al modulo (null = nessuna scadenza).
            $table->timestamp('scade_il')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'module']);
        });

        Schema::create('module_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('module', 50);
            $table->boolean('attivo')->default(true);
            $table->timestamps();

            $table->unique(['user_id', 'module']);
        });

        // L'installazione esistente usa il modulo sicurezza: va acceso ovunque,
        // altrimenti al primo accesso dopo l'aggiornamento nessuno vedrebbe
        // più i propri cantieri.
        $adesso = now();

        $righeOrganizzazioni = DB::table('organizations')->pluck('id')->map(fn ($id) => [
            'organization_id' => $id,
            'module' => 'sicurezza',
            'attivo' => true,
            'created_at' => $adesso,
            'updated_at' => $adesso,
        ])->all();

        if ($righeOrganizzazioni !== []) {
            DB::table('module_organization')->insert($righeOrganizzazioni);
        }

        $righeUtenti = DB::table('users')->pluck('id')->map(fn ($id) => [
            'user_id' => $id,
            'module' => 'sicurezza',
            'attivo' => true,
            'created_at' => $adesso,
            'updated_at' => $adesso,
        ])->all();

        if ($righeUtenti !== []) {
            DB::table('module_user')->insert($righeUtenti);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('module_user');
        Schema::dropIfExists('module_organization');
    }
};
