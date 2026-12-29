<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Le prime anteprime fatte da sé sulle tavole DWG e DXF ritraevano un terzo
 * del disegno, a colori: sopra una tavola vera non si capiva dove fosse il
 * punto. Si buttano, e la webapp le rifà più da vicino e in grigio alla
 * prossima apertura della tavola.
 *
 * Solo quelle dei punti con il cono, cioè dell'app: le altre le ha fotografate
 * chi ha posato il punto, dalla vista che aveva scelto, e restano.
 */
return new class extends Migration
{
    public function up(): void
    {
        $punti = DB::table('punti_foto')
            ->whereNotNull('anteprima_path')
            ->whereNotNull('direzione')
            ->whereIn('disegno_id', DB::table('disegni')->where('formato', '!=', 'pdf')->select('id'))
            ->pluck('anteprima_path', 'id');

        // `updated_at` cambia la firma dei punti: le tavole già aperte rileggono.
        DB::table('punti_foto')->whereIn('id', $punti->keys())->update(['anteprima_path' => null, 'updated_at' => now()]);
        Storage::disk('public')->delete($punti->values()->all());
    }

    public function down(): void
    {
        // Le immagini non tornano, e non servono: si rifanno da sé.
    }
};
