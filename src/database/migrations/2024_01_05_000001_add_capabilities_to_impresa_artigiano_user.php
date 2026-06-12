<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['impresa_user' => 'impresa_id', 'artigiano_user' => 'artigiano_id'] as $table => $fk) {
            Schema::table($table, function (Blueprint $t) {
                $t->enum('role', ['owner', 'member'])->default('member')->after('user_id');
                $t->json('capabilities')->nullable()->after('role');
            });

            // Il primo utente associato a ciascuna entità (id pivot più basso) è il proprietario.
            DB::statement(
                "UPDATE {$table} pu ".
                "JOIN (SELECT {$fk} AS ent, MIN(id) AS min_id FROM {$table} GROUP BY {$fk}) m ".
                "ON pu.id = m.min_id SET pu.role = 'owner'"
            );
        }
    }

    public function down(): void
    {
        foreach (['impresa_user', 'artigiano_user'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropColumn(['role', 'capabilities']);
            });
        }
    }
};
