<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cantiere_user', function (Blueprint $table) {
            // owner = proprietario del cantiere (tutte le capacità);
            // member = utente con cui è condiviso, soggetto a capabilities.
            $table->enum('role', ['owner', 'member'])->default('member')->after('user_id');
            // Elenco capacità concesse al membro (es. ["condividi"]). Estensibile.
            $table->json('capabilities')->nullable()->after('role');
        });

        // Le righe esistenti: il primo utente associato a ciascun cantiere
        // (id pivot più basso) è il proprietario.
        DB::statement(
            'UPDATE cantiere_user cu '.
            'JOIN (SELECT cantiere_id, MIN(id) AS min_id FROM cantiere_user GROUP BY cantiere_id) m '.
            'ON cu.id = m.min_id SET cu.role = \'owner\''
        );
    }

    public function down(): void
    {
        Schema::table('cantiere_user', function (Blueprint $table) {
            $table->dropColumn(['role', 'capabilities']);
        });
    }
};
