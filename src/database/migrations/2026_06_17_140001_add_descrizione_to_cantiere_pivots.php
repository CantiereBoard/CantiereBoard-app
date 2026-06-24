<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Breve descrizione (max 50 char) dell'impresa/artigiano nel contesto
        // dello specifico cantiere, mostrata come sottotitolo.
        Schema::table('cantiere_impresa', function (Blueprint $table) {
            $table->string('descrizione', 50)->nullable()->after('ruolo');
        });

        Schema::table('cantiere_artigiano', function (Blueprint $table) {
            $table->string('descrizione', 50)->nullable()->after('artigiano_id');
        });
    }

    public function down(): void
    {
        Schema::table('cantiere_impresa', function (Blueprint $table) {
            $table->dropColumn('descrizione');
        });

        Schema::table('cantiere_artigiano', function (Blueprint $table) {
            $table->dropColumn('descrizione');
        });
    }
};
