<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cantieri', function (Blueprint $table) {
            $table->id();
            $table->string('nome');
            $table->string('codice')->nullable();
            $table->string('indirizzo')->nullable();
            $table->string('comune')->nullable();
            $table->string('committente')->nullable();
            $table->text('descrizione')->nullable();
            $table->date('data_inizio')->nullable();
            $table->date('data_fine_presunta')->nullable();
            $table->enum('stato', ['progettazione', 'esecuzione', 'chiuso'])->default('progettazione');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cantieri');
    }
};
