<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cantieri', function (Blueprint $table) {
            $table->uuid('token_pubblico')->nullable()->unique()->after('stato');
        });
    }

    public function down(): void
    {
        Schema::table('cantieri', function (Blueprint $table) {
            $table->dropColumn('token_pubblico');
        });
    }
};
