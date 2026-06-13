<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Imprese segnate come presenti in cantiere nel verbale.
        Schema::create('verbale_impresa', function (Blueprint $table) {
            $table->foreignId('verbale_id')->constrained('verbali')->cascadeOnDelete();
            $table->foreignId('impresa_id')->constrained('imprese')->cascadeOnDelete();
            $table->primary(['verbale_id', 'impresa_id']);
        });

        // Artigiani segnati come presenti in cantiere nel verbale.
        Schema::create('verbale_artigiano', function (Blueprint $table) {
            $table->foreignId('verbale_id')->constrained('verbali')->cascadeOnDelete();
            $table->foreignId('artigiano_id')->constrained('artigiani')->cascadeOnDelete();
            $table->primary(['verbale_id', 'artigiano_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('verbale_impresa');
        Schema::dropIfExists('verbale_artigiano');
    }
};
