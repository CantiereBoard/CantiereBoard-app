<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Introduce la multi-tenancy: ogni dato appartiene a un'organizzazione.
 *
 * Su un'installazione singola esiste una sola organizzazione e la cosa resta
 * invisibile all'utente; nel SaaS ogni cliente è un'organizzazione isolata
 * dalle altre. Aggiungerla adesso costa una migration, aggiungerla dopo con
 * dati in produzione costerebbe molto di più.
 *
 * I dati preesistenti vengono tutti assegnati a un'organizzazione di default:
 * nessuna riga viene persa o modificata nel contenuto.
 */
return new class extends Migration
{
    /**
     * Tabelle radice del dominio. Le entità figlie (documents, verbali, pivot
     * di condivisione) non portano organization_id: sono raggiungibili solo
     * attraverso un padre già isolato, e denormalizzare il tenant su di esse
     * aggiungerebbe solo occasioni di disallineamento.
     */
    private array $tabelle = ['users', 'cantieri', 'imprese', 'artigiani', 'document_types'];

    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $table) {
            $table->id();
            $table->string('nome');
            $table->string('slug')->unique();
            // Piano commerciale nel SaaS (null = installazione self-hosted).
            // I moduli concessi dal piano vivono in module_organization.
            $table->string('piano')->nullable();
            // Sospensione di un tenant (mancato pagamento, prova scaduta):
            // gli utenti restano ma non possono più autenticarsi.
            $table->boolean('attiva')->default(true);
            $table->timestamps();
        });

        $organizationId = DB::table('organizations')->insertGetId([
            'nome' => config('app.name', 'CantiereBoard'),
            'slug' => 'default',
            'attiva' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($this->tabelle as $tabella) {
            // Colonna prima nullable: le righe esistenti non hanno ancora un
            // tenant e un vincolo NOT NULL le rifiuterebbe.
            Schema::table($tabella, function (Blueprint $table) {
                $table->foreignId('organization_id')
                    ->nullable()
                    ->after('id')
                    ->constrained('organizations')
                    ->cascadeOnDelete();
            });

            DB::table($tabella)->update(['organization_id' => $organizationId]);

            // Backfill completato: ora il vincolo può diventare obbligatorio.
            Schema::table($tabella, function (Blueprint $table) {
                $table->unsignedBigInteger('organization_id')->nullable(false)->change();
            });
        }

        // I tipi di documento erano unici a livello globale. Con più tenant,
        // ogni organizzazione deve poter avere il proprio "DURC".
        Schema::table('document_types', function (Blueprint $table) {
            $table->dropUnique('document_types_nome_scope_unique');
            $table->unique(['organization_id', 'nome', 'scope']);
        });
    }

    public function down(): void
    {
        Schema::table('document_types', function (Blueprint $table) {
            $table->dropUnique(['organization_id', 'nome', 'scope']);
        });

        foreach ($this->tabelle as $tabella) {
            Schema::table($tabella, function (Blueprint $table) {
                $table->dropForeign(['organization_id']);
                $table->dropColumn('organization_id');
            });
        }

        Schema::dropIfExists('organizations');

        Schema::table('document_types', function (Blueprint $table) {
            $table->unique(['nome', 'scope']);
        });
    }
};
