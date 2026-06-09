<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cantiere_impresa', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cantiere_id')->constrained('cantieri')->cascadeOnDelete();
            $table->foreignId('impresa_id')->constrained('imprese')->cascadeOnDelete();
            $table->enum('ruolo', ['affidataria', 'esecutrice', 'subappaltatrice', 'altro'])->default('esecutrice');
            $table->timestamps();

            $table->unique(['cantiere_id', 'impresa_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cantiere_impresa');
    }
};
