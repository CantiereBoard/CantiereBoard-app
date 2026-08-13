<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Contracts\Encryption\DecryptException;

/**
 * Da "un canale ntfy per utente" a "quanti canali vuole, di quanti tipi
 * vuole".
 *
 * La prima versione teneva la configurazione ntfy in tre colonne di `users`.
 * Va benissimo finché il canale è uno solo: al secondo tipo di servizio
 * servirebbero altre colonne, e a chi ne vuole due dello stesso tipo — il
 * topic dell'ufficio e quello personale — si potrebbe solo dire di no.
 *
 * Qui la configurazione diventa una riga con un blob JSON la cui forma la
 * decide la classe del canale (vedi App\Notifiche\Canale). Il database non sa
 * cos'è un token Telegram, e non deve saperlo.
 *
 * **Il blob è cifrato per intero**, non solo i campi segreti: sapere quali
 * chiavi di un JSON cifrare vorrebbe dire che il database conosce la forma
 * della configurazione, cioè esattamente ciò che questa tabella evita.
 *
 * I canali ntfy già configurati vengono travasati qui: nessuno deve
 * riconfigurare qualcosa che aveva già fatto. Il segreto va decifrato e
 * ricifrato dentro il blob, perché la vecchia colonna aveva il proprio cast.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('canali_notifica', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();

            // La chiave del canale in config/notifiche.php: 'ntfy', 'telegram'.
            $table->string('tipo', 40);

            // Nome scelto dall'utente per distinguere due canali dello stesso
            // tipo. Facoltativo: senza, l'interfaccia mostra il riassunto che
            // costruisce il canale.
            $table->string('etichetta')->nullable();

            // TEXT perché cifrato: il testo cifrato è molto più lungo
            // dell'originale.
            $table->text('configurazione');

            // Sospendere un canale senza cancellarlo: durante le ferie, o
            // mentre si capisce perché un bot non risponde.
            $table->boolean('attivo')->default(true);

            // Quando la prova è riuscita l'ultima volta. Una configurazione
            // mai provata è una configurazione di cui non si sa nulla.
            $table->timestamp('provato_il')->nullable();

            $table->timestamps();

            // L'invio parte da qui: i canali attivi di un destinatario.
            $table->index(['user_id', 'attivo']);
        });

        $this->travasaNtfy();

        if (Schema::hasColumn('users', 'ntfy_url')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn(['ntfy_url', 'ntfy_username', 'ntfy_password']);
            });
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('ntfy_url')->nullable();
            $table->string('ntfy_username')->nullable();
            $table->text('ntfy_password')->nullable();
        });

        $this->riportaNtfy();

        Schema::dropIfExists('canali_notifica');
    }

    /** Ogni utente con un URL ntfy diventa una riga della nuova tabella. */
    private function travasaNtfy(): void
    {
        if (! Schema::hasColumn('users', 'ntfy_url')) {
            return;
        }

        $adesso = now();

        DB::table('users')
            ->whereNotNull('ntfy_url')
            ->where('ntfy_url', '<>', '')
            ->orderBy('id')
            ->each(function ($utente) use ($adesso) {
                DB::table('canali_notifica')->insert([
                    'user_id' => $utente->id,
                    'tipo' => 'ntfy',
                    'etichetta' => null,
                    'configurazione' => $this->cifra([
                        'url' => $utente->ntfy_url,
                        'username' => $utente->ntfy_username ?: null,
                        'password' => $this->decifra($utente->ntfy_password),
                    ]),
                    'attivo' => true,
                    'provato_il' => null,
                    'created_at' => $adesso,
                    'updated_at' => $adesso,
                ]);
            });
    }

    /** Il percorso inverso, perché una migrazione deve poter tornare indietro. */
    private function riportaNtfy(): void
    {
        DB::table('canali_notifica')
            ->where('tipo', 'ntfy')
            ->orderBy('id')
            ->each(function ($canale) {
                $configurazione = $this->decifraArray($canale->configurazione);

                if ($configurazione === null) {
                    return;
                }

                // Se un utente aveva più canali ntfy sopravvive il primo: le
                // vecchie colonne ne reggono uno solo, ed è il prezzo — noto e
                // annunciato — di tornare a una struttura più povera.
                DB::table('users')->where('id', $canale->user_id)->whereNull('ntfy_url')->update([
                    'ntfy_url' => $configurazione['url'] ?? null,
                    'ntfy_username' => $configurazione['username'] ?? null,
                    'ntfy_password' => isset($configurazione['password']) && $configurazione['password'] !== null
                        ? Crypt::encryptString((string) $configurazione['password'])
                        : null,
                ]);
            });
    }

    /** Stesso formato del cast 'encrypted:array' di Eloquent. */
    private function cifra(array $valore): string
    {
        return Crypt::encryptString(json_encode($valore, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function decifraArray(?string $cifrato): ?array
    {
        $chiaro = $this->decifra($cifrato);

        return $chiaro === null ? null : json_decode($chiaro, true);
    }

    /**
     * Un segreto che non si decifra non deve fermare la migrazione: succede se
     * APP_KEY è cambiata, e in quel caso quel segreto è perso comunque. Meglio
     * un canale da riconfigurare che un aggiornamento bloccato a metà.
     */
    private function decifra(?string $cifrato): ?string
    {
        if ($cifrato === null || $cifrato === '') {
            return null;
        }

        try {
            return Crypt::decryptString($cifrato);
        } catch (DecryptException $e) {
            Log::warning('[canali] segreto non decifrabile durante la migrazione: '.$e->getMessage());

            return null;
        }
    }
};
