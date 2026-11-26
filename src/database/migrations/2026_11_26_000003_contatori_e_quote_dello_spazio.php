<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Le quote di spazio, e quello che serve per contarlo.
 *
 * **Le quote.** Una sull'organizzazione, che decide il super amministratore, e
 * una su ogni persona, che decide l'amministratore dello studio. Nulla vuol
 * dire senza limite: è com'erano tutti fino a oggi, e com'è giusto che resti
 * un'installazione per conto proprio.
 *
 * **I contatori.** Non sono colonne che si incrementano: lo spazio si somma
 * ogni volta dalle righe dei file (vedi `SpazioOccupato`). Un contatore da
 * tenere allineato andrebbe toccato in ognuno dei punti in cui un file se ne
 * va — la cancellazione del cantiere, lo spostamento di un utente, la fusione
 * di due anagrafiche — e quello dimenticato lo farebbe derivare per sempre.
 * La somma invece è giusta per costruzione: un file conta finché c'è la sua
 * riga.
 *
 * Per sommare servono il peso e chi l'ha caricato su ogni riga:
 *
 * - `documents.user_id`: i documenti non sapevano chi li avesse caricati. Quelli
 *   già presenti restano senza, e contano per lo studio ma non per nessuno.
 * - `foto_verbale.dimensione` e `corsi_aggiornamento.attestato_dimensione`: il
 *   peso non si era mai segnato.
 *
 * I pesi che mancano si leggono dal disco, una volta sola. Le righe il cui file
 * non c'è più restano a zero: non occupano niente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->unsignedBigInteger('quota_spazio')->nullable()->after('attiva');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->unsignedBigInteger('quota_spazio')->nullable()->after('role');
        });

        Schema::table('documents', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('cantiere_id')->constrained('users')->nullOnDelete();
        });

        Schema::table('foto_verbale', function (Blueprint $table) {
            $table->unsignedBigInteger('dimensione')->nullable()->after('nome');
        });

        Schema::table('corsi_aggiornamento', function (Blueprint $table) {
            $table->unsignedBigInteger('attestato_dimensione')->nullable()->after('attestato_nome');
        });

        $this->pesaDalDisco('allegati', 'path', 'dimensione');
        $this->pesaDalDisco('documents', 'file_path', 'dimensione');
        $this->pesaDalDisco('disegni', 'file_path', 'dimensione');
        $this->pesaDalDisco('foto_verbale', 'path', 'dimensione');
        $this->pesaDalDisco('corsi_aggiornamento', 'attestato_path', 'attestato_dimensione');
    }

    public function down(): void
    {
        Schema::table('corsi_aggiornamento', function (Blueprint $table) {
            $table->dropColumn('attestato_dimensione');
        });

        Schema::table('foto_verbale', function (Blueprint $table) {
            $table->dropColumn('dimensione');
        });

        Schema::table('documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('quota_spazio');
        });

        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn('quota_spazio');
        });
    }

    /** Scrive il peso del file nelle righe che non ce l'hanno. */
    private function pesaDalDisco(string $tabella, string $percorso, string $peso): void
    {
        $disco = Storage::disk('public');

        DB::table($tabella)
            ->whereNull($peso)
            ->whereNotNull($percorso)
            ->select(['id', $percorso])
            ->chunkById(500, function ($righe) use ($tabella, $percorso, $peso, $disco) {
                foreach ($righe as $riga) {
                    $byte = $disco->exists($riga->{$percorso}) ? $disco->size($riga->{$percorso}) : 0;

                    DB::table($tabella)->where('id', $riga->id)->update([$peso => $byte]);
                }
            });
    }
};
