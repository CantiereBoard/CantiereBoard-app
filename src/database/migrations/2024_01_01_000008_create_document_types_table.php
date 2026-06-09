<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_types', function (Blueprint $table) {
            $table->id();
            $table->string('nome');
            // A quale entita' si applica il tipo di documento
            $table->enum('scope', ['cantiere', 'impresa', 'artigiano']);
            $table->boolean('obbligatorio')->default(true);
            $table->boolean('richiede_scadenza')->default(false);
            $table->text('descrizione')->nullable();
            $table->timestamps();

            $table->unique(['nome', 'scope']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_types');
    }
};
