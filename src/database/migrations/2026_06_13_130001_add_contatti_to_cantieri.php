<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cantieri', function (Blueprint $table) {
            // Email del committente e dati del direttore dei lavori: usati come
            // destinatari quando si invia un verbale.
            $table->string('committente_email')->nullable()->after('committente');
            $table->string('direttore_lavori_nome')->nullable()->after('committente_email');
            $table->string('direttore_lavori_email')->nullable()->after('direttore_lavori_nome');
        });
    }

    public function down(): void
    {
        Schema::table('cantieri', function (Blueprint $table) {
            $table->dropColumn(['committente_email', 'direttore_lavori_nome', 'direttore_lavori_email']);
        });
    }
};
