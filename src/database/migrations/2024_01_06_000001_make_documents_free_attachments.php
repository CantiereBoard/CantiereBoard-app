<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            // Gli allegati liberi non hanno un tipo predefinito: hanno un titolo.
            $table->dropForeign(['document_type_id']);
            $table->foreignId('document_type_id')->nullable()->change();
            $table->foreign('document_type_id')->references('id')->on('document_types')->cascadeOnDelete();

            $table->string('titolo')->nullable()->after('document_type_id');
        });
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn('titolo');
            $table->dropForeign(['document_type_id']);
            $table->foreignId('document_type_id')->nullable(false)->change();
            $table->foreign('document_type_id')->references('id')->on('document_types')->cascadeOnDelete();
        });
    }
};
