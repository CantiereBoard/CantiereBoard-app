<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Timbro e firma di CSP e CSE, un PNG ciascuno, da stampare nell'ultima
 * pagina del PSC. Sul piano solo i percorsi: vedi FirmePiano.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('piani_sicurezza', function (Blueprint $table) {
            $table->json('firme')->nullable()->after('testi_rischi');
        });
    }

    public function down(): void
    {
        Schema::table('piani_sicurezza', function (Blueprint $table) {
            $table->dropColumn('firme');
        });
    }
};
