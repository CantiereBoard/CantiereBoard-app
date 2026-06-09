<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cantiere_artigiano', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cantiere_id')->constrained('cantieri')->cascadeOnDelete();
            $table->foreignId('artigiano_id')->constrained('artigiani')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['cantiere_id', 'artigiano_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cantiere_artigiano');
    }
};
