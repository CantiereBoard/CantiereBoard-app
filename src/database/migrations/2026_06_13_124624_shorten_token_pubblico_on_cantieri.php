<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // I token esistenti sono UUID a 36 caratteri: vanno azzerati prima di
        // restringere la colonna. I vecchi link pubblici vanno rigenerati nel
        // nuovo formato corto dalla scheda del cantiere.
        DB::table('cantieri')->whereNotNull('token_pubblico')->update(['token_pubblico' => null]);

        Schema::table('cantieri', function (Blueprint $table) {
            $table->string('token_pubblico', 10)->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('cantieri')->whereNotNull('token_pubblico')->update(['token_pubblico' => null]);

        Schema::table('cantieri', function (Blueprint $table) {
            $table->uuid('token_pubblico')->nullable()->change();
        });
    }
};
