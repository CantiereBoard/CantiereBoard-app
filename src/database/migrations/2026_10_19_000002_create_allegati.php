<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * I file attaccati a note, cose da fare e commenti: più d'uno per riga.
 *
 * Fino a qui cose da fare e commenti avevano una foto sola, in due colonne
 * della riga. Ma il parapetto mancante si fotografa da due lati, e un rilievo è
 * una serie di scatti più lo schizzo in PDF: una casella sola costringeva a
 * scegliere quale tenere, o a scrivere tre commenti per tre foto.
 *
 * ## Una tabella per tutti, non una per ciascuno
 *
 * La forma è la stessa ovunque — un file, il suo nome, chi l'ha caricato — e
 * così lo sono le cose da fare con quei file: mostrarli dopo il controllo di
 * accesso, portarli nell'esportazione, cancellarli con la riga a cui stanno.
 * Una tabella polimorfa, come i documenti, fa scrivere quelle regole una volta.
 * I verbali restano con le loro foto: hanno numero e didascalia, e il PDF le
 * richiama per numero.
 *
 * ## Le foto che ci sono già
 *
 * Si travasano qui, e le due colonne se ne vanno: una foto che stesse in due
 * posti sarebbe una foto da cercare in due posti. Il file sul disco non si
 * tocca, cambia solo la riga che lo indica.
 */
return new class extends Migration
{
    /** Le tabelle che perdono la colonna della foto, con il loro alias. */
    private const TRAVASI = [
        'cose_da_fare' => 'cosa_da_fare',
        'commenti_cosa_da_fare' => 'commento_cosa_da_fare',
    ];

    public function up(): void
    {
        Schema::create('allegati', function (Blueprint $table) {
            $table->id();
            // Gli alias del morphMap (vedi AppServiceProvider): `nota`,
            // `cosa_da_fare`, `commento_cosa_da_fare`.
            $table->string('allegabile_type', 40);
            $table->unsignedBigInteger('allegabile_id');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('path');
            $table->string('nome');
            $table->string('mime', 120)->nullable();
            $table->unsignedBigInteger('dimensione')->nullable();
            // L'ordine in cui sono stati scelti: chi fotografa una facciata da
            // sinistra a destra la vuole rivedere così.
            $table->unsignedInteger('ordine')->default(0);
            $table->timestamps();

            $table->index(['allegabile_type', 'allegabile_id'], 'allegati_allegabile');
        });

        foreach (self::TRAVASI as $tabella => $alias) {
            DB::table($tabella)
                ->whereNotNull('foto_path')
                ->orderBy('id')
                ->get(['id', 'user_id', 'foto_path', 'foto_nome', 'created_at', 'updated_at'])
                ->each(fn ($riga) => DB::table('allegati')->insert([
                    'allegabile_type' => $alias,
                    'allegabile_id' => $riga->id,
                    'user_id' => $riga->user_id,
                    'path' => $riga->foto_path,
                    'nome' => $riga->foto_nome ?: basename($riga->foto_path),
                    'mime' => $this->mime($riga->foto_path),
                    'dimensione' => null,
                    'ordine' => 1,
                    'created_at' => $riga->updated_at ?? $riga->created_at,
                    'updated_at' => $riga->updated_at ?? $riga->created_at,
                ]));

            Schema::table($tabella, function (Blueprint $table) {
                $table->dropColumn(['foto_path', 'foto_nome']);
            });
        }
    }

    public function down(): void
    {
        // Di ritorno si salva la prima foto di ogni riga: è tutto quello che le
        // due colonne sanno tenere. Le altre restano sul disco, senza riga.
        foreach (self::TRAVASI as $tabella => $alias) {
            Schema::table($tabella, function (Blueprint $table) {
                $table->string('foto_path')->nullable();
                $table->string('foto_nome')->nullable();
            });

            DB::table('allegati')
                ->where('allegabile_type', $alias)
                ->orderBy('ordine')
                ->orderBy('id')
                ->get()
                ->unique('allegabile_id')
                ->each(fn ($a) => DB::table($tabella)->where('id', $a->allegabile_id)->update([
                    'foto_path' => $a->path,
                    'foto_nome' => $a->nome,
                ]));
        }

        Schema::dropIfExists('allegati');
    }

    /** Dall'estensione: le foto di prima non si erano segnate il tipo. */
    private function mime(string $percorso): ?string
    {
        return match (strtolower(pathinfo($percorso, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            'heic' => 'image/heic',
            'heif' => 'image/heif',
            default => null,
        };
    }
};
