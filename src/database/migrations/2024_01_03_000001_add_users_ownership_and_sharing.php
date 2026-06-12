<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_admin')->default(false)->after('password');
        });

        // L'amministratore di default vede tutto.
        DB::table('users')->where('email', 'admin@bcse.local')->update(['is_admin' => true]);

        Schema::create('cantiere_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cantiere_id')->constrained('cantieri')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['cantiere_id', 'user_id']);
        });

        Schema::create('impresa_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('impresa_id')->constrained('imprese')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['impresa_id', 'user_id']);
        });

        Schema::create('artigiano_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('artigiano_id')->constrained('artigiani')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['artigiano_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('artigiano_user');
        Schema::dropIfExists('impresa_user');
        Schema::dropIfExists('cantiere_user');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_admin');
        });
    }
};
