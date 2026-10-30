<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Chi risponde di un programma lavori, e chi può modificare cosa su un
 * cantiere condiviso.
 *
 * **`gantt.responsabile_id`** — il diagramma è di qualcuno. Le sue lavorazioni
 * in ritardo e da programmare finiscono nella dashboard di quella persona e di
 * nessun altro: il coordinatore che vede il cantiere non deve trovarsi in cima
 * alla pagina i ritardi di un programma che non ha scritto e non tocca a lui
 * rimettere in pari. Nasce con chi crea il diagramma; per quelli che ci sono
 * già, che non sanno chi li ha creati, si prende il proprietario del cantiere.
 * Se la persona viene eliminata il campo torna nullo e il diagramma ricade sul
 * proprietario, come quelli vecchi.
 *
 * **Permessi per area** — la condivisione diceva solo «vedi il cantiere», e chi
 * lo vedeva poteva modificare tutto. Arrivano due capacità nuove sul pivot,
 * `pianificazione` e `sicurezza`. Chi aveva già il cantiere condiviso le riceve
 * tutte e due: toglierle in silenzio vorrebbe dire scoprire domani di non poter
 * più fare quello che si faceva ieri. Le toglie il proprietario, a chi vuole.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gantt', function (Blueprint $table) {
            $table->foreignId('responsabile_id')->nullable()->after('cantiere_id')
                ->constrained('users')->nullOnDelete();
        });

        $proprietari = DB::table('cantiere_user')->where('role', 'owner')->pluck('user_id', 'cantiere_id');

        foreach ($proprietari as $cantiere => $utente) {
            DB::table('gantt')->where('cantiere_id', $cantiere)->update(['responsabile_id' => $utente]);
        }

        DB::table('cantiere_user')->where('role', '<>', 'owner')->orderBy('id')->each(function ($riga) {
            $capacita = json_decode($riga->capabilities ?? '[]', true) ?: [];
            $capacita = array_values(array_unique([...$capacita, 'pianificazione', 'sicurezza']));

            DB::table('cantiere_user')->where('id', $riga->id)->update(['capabilities' => json_encode($capacita)]);
        });
    }

    public function down(): void
    {
        Schema::table('gantt', function (Blueprint $table) {
            $table->dropConstrainedForeignId('responsabile_id');
        });

        DB::table('cantiere_user')->where('role', '<>', 'owner')->orderBy('id')->each(function ($riga) {
            $capacita = array_values(array_diff(json_decode($riga->capabilities ?? '[]', true) ?: [], ['pianificazione', 'sicurezza']));

            DB::table('cantiere_user')->where('id', $riga->id)->update(['capabilities' => json_encode($capacita)]);
        });
    }
};
