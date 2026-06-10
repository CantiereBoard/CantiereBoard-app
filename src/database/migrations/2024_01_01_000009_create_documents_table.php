<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_type_id')->constrained('document_types')->cascadeOnDelete();

            // Entita' a cui il documento e' associato: Cantiere, Impresa o Artigiano
            $table->morphs('documentable');

            // Contesto cantiere per i documenti di impresa/artigiano (es. il POS e' per cantiere).
            // Alla cancellazione del cantiere il riferimento viene azzerato (null on delete)
            // cosi' i documenti di imprese/artigiani non vengono eliminati.
            $table->foreignId('cantiere_id')->nullable()->constrained('cantieri')->nullOnDelete();

            $table->string('file_path');
            $table->string('nome_file');
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('dimensione')->nullable();
            $table->date('data_scadenza')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();

            $table->index(['documentable_type', 'documentable_id', 'document_type_id'], 'documents_documentable_type_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('documents');
    }
};
