<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            // Da "cascade on delete" a "null on delete": eliminando un cantiere
            // i documenti di imprese/artigiani non vengono cancellati.
            $table->dropForeign(['cantiere_id']);
            $table->foreign('cantiere_id')->references('id')->on('cantieri')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropForeign(['cantiere_id']);
            $table->foreign('cantiere_id')->references('id')->on('cantieri')->cascadeOnDelete();
        });
    }
};
