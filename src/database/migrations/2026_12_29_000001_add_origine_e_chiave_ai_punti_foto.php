<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Due cose sui punti foto, nate con l'app per telefono.
 *
 * - `coordinate_locali`: sui disegni di CAD il visualizzatore sottrae a tutto
 *   un'origine sua, e i punti posati dal web si salvavano senza riaggiungerla.
 *   L'app scrive invece le coordinate del file, e i suoi punti finivano fuori
 *   dalla vista. Da qui in poi si salvano sempre quelle del file; i punti
 *   posati prima dal web restano segnati, perché l'origine la conosce solo il
 *   browser a tavola aperta. Su un PDF l'origine è zero e non cambia niente.
 * - `chiave`: la mette l'app, una per foto. Se la risposta a un caricamento si
 *   perde per strada, al secondo invio si ritrova il punto già creato invece
 *   di farne un doppione.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('punti_foto', function (Blueprint $table) {
            $table->boolean('coordinate_locali')->default(false)->after('y');
            $table->string('chiave', 64)->nullable()->after('user_id');
            $table->unique(['user_id', 'chiave']);
        });

        // I punti dell'app si riconoscono: hanno l'ampiezza del cono, o
        // aspettano di essere posizionati. Il web non ha mai scritto né l'una
        // né l'altra.
        DB::table('punti_foto')
            ->whereNull('apertura')
            ->where('da_posizionare', false)
            ->whereIn('disegno_id', DB::table('disegni')->where('formato', '!=', 'pdf')->select('id'))
            ->update(['coordinate_locali' => true]);
    }

    public function down(): void
    {
        Schema::table('punti_foto', function (Blueprint $table) {
            // L'indice unico può essere quello che regge la chiave esterna di
            // `user_id`: prima di toglierlo gliene serve un altro.
            $table->index('user_id');
        });
        Schema::table('punti_foto', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'chiave']);
            $table->dropColumn(['coordinate_locali', 'chiave']);
        });
    }
};
