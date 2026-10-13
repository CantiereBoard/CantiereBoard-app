<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ogni disegno ha la sua miniatura.
 *
 * In un elenco di tavole i nomi si somigliano tutti — «Pianta PT rev B»,
 * «Pianta PT rev C» — e quello che fa riconoscere la tavola giusta è vederla.
 * La miniatura è un'immagine piccola di quello che il visualizzatore mostra, e
 * la compone il browser: è l'unico posto in cui un disegno viene disegnato, e
 * sul server non c'è niente che sappia farlo.
 *
 * Qui sta solo il percorso del file. Nullo vuol dire «non ancora fatta», che è
 * lo stato di tutte le tavole caricate prima di oggi: se la fanno da sole la
 * prima volta che qualcuno le apre.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('disegni', function (Blueprint $table) {
            $table->string('miniatura_path')->nullable()->after('dxf_path');
        });
    }

    public function down(): void
    {
        Schema::table('disegni', function (Blueprint $table) {
            $table->dropColumn('miniatura_path');
        });
    }
};
