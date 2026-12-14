<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le cose da fare personali stanno anche sul kanban, e il kanban ha quattro
 * colonne: da fare, in corso, in attesa, fatte. Le ultime le diceva già
 * `fatta_il`; per le due di mezzo servono le date, come in `cose_da_fare`,
 * perché la scheda dice da quanto una cosa è in corso o aspetta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cose_personali', function (Blueprint $table) {
            $table->timestamp('in_corso_dal')->nullable()->after('priorita');
            $table->timestamp('in_attesa_dal')->nullable()->after('in_corso_dal');
        });
    }

    public function down(): void
    {
        Schema::table('cose_personali', function (Blueprint $table) {
            $table->dropColumn(['in_corso_dal', 'in_attesa_dal']);
        });
    }
};
