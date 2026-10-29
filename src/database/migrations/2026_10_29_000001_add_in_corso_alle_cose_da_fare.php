<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo stato «ci sto lavorando» delle cose da fare, per il kanban dello studio.
 *
 * Fra «da fare» e «fatta» mancava il momento in cui una voce è stata presa in
 * mano: senza, una colonna «in corso» dovrebbe indovinarlo, e due colleghi
 * partirebbero sulla stessa pratica. Si tiene **da quando**, come per
 * l'attesa: «in corso da tre settimane» dice che qualcosa si è inceppato.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cose_da_fare', function (Blueprint $table) {
            $table->timestamp('in_corso_dal')->nullable()->after('priorita');
        });
    }

    public function down(): void
    {
        Schema::table('cose_da_fare', function (Blueprint $table) {
            $table->dropColumn('in_corso_dal');
        });
    }
};
