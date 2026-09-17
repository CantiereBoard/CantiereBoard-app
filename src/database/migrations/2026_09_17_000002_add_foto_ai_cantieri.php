<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Una foto per ogni cantiere, per riconoscerlo a colpo d'occhio nell'elenco.
 *
 * Una colonna e non una tabella: la foto è una sola, e un cantiere senza è un
 * cantiere normale. Il file è una miniatura quadrata già rimpicciolita (vedi
 * MiniaturaCantiere).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cantieri', function (Blueprint $table) {
            $table->string('foto_path')->nullable()->after('descrizione');
        });
    }

    public function down(): void
    {
        Schema::table('cantieri', function (Blueprint $table) {
            $table->dropColumn('foto_path');
        });
    }
};
