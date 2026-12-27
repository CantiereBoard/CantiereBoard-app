<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Il cono ottico dei punti foto: da dove si guardava, oltre che da dove si
 * scattava. Serve all'app per telefono (CantiereBoard Foto) e rende le foto
 * riutilizzabili in Wedge senza riposizionarle.
 *
 * - `direzione`: gradi in senso **antiorario** a partire dall'asse +X del
 *   disegno, come nel CAD (Y verso l'alto). Null = punto senza direzione,
 *   come quelli posati finora dal web.
 * - `apertura`: ampiezza totale del cono in gradi (il «fov» di Wedge).
 * - `da_posizionare`: la foto è di una serie scattata in un'area e il punto
 *   è appoggiato al centro dell'area in attesa del posizionamento vero.
 *
 * Colonne nullable e con default: i punti che ci sono restano come sono.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('punti_foto', function (Blueprint $table) {
            $table->double('direzione')->nullable()->after('y');
            $table->double('apertura')->nullable()->after('direzione');
            $table->boolean('da_posizionare')->default(false)->after('apertura');
        });
    }

    public function down(): void
    {
        Schema::table('punti_foto', function (Blueprint $table) {
            $table->dropColumn(['direzione', 'apertura', 'da_posizionare']);
        });
    }
};
