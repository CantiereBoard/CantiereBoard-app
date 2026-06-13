<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('verbali', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cantiere_id')->constrained('cantieri')->cascadeOnDelete();
            $table->string('titolo')->nullable();
            $table->date('data_verbale');
            $table->text('contenuto')->nullable();
            $table->json('tags')->nullable();
            // Indirizzi email aggiuntivi inseriti liberamente dall'utente.
            $table->json('email_extra')->nullable();
            // Snapshot dei destinatari a cui il verbale è stato effettivamente inviato.
            $table->json('destinatari')->nullable();
            $table->enum('stato', ['bozza', 'inviato'])->default('bozza');
            $table->timestamp('inviato_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['cantiere_id', 'data_verbale']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('verbali');
    }
};
