<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Via la spunta «manda anche una email» dai promemoria.
 *
 * Era una scelta sul singolo promemoria, fatta da chi lo imposta, e si
 * sovrapponeva a quella — permanente e del destinatario — sui canali di
 * notifica. Il risultato era che senza la spunta l'email arrivava lo stesso,
 * mandata dal canale, e nessuno capiva perché.
 *
 * Adesso la regola è una sola e sta in un posto solo: **la notifica va, sempre
 * nella sua forma completa, sui canali che il destinatario ha scelto di
 * usare**. Chi non vuole le email sospende il canale email dalle sue
 * impostazioni, e vale per tutte le notifiche invece che promemoria per
 * promemoria.
 *
 * La colonna se ne va perché nessuno la legge più, e una colonna che nessuno
 * legge è una domanda a cui qualcuno prima o poi proverà a rispondere.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lavorazione_promemoria', function (Blueprint $table) {
            $table->dropColumn('via_email');
        });
    }

    public function down(): void
    {
        Schema::table('lavorazione_promemoria', function (Blueprint $table) {
            $table->boolean('via_email')->default(false)->after('nota');
        });
    }
};
