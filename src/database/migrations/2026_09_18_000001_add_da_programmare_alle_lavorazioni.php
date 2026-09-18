<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Da programmare»: la lavorazione che c'è ma non si sa ancora quando.
 *
 * Nel cronoprogramma ci sono voci che aspettano qualcos'altro — il preventivo
 * dell'impresa, una pratica, una decisione del committente — e che restano lì
 * senza date, o con date messe tanto per riempire. Finché stanno solo dentro al
 * diagramma nessuno se ne ricorda: chi apre la pianificazione guarda cosa
 * comincia adesso, non cosa manca.
 *
 * La spunta le porta nella dashboard, fra le cose che chiedono una decisione.
 * È un'informazione della lavorazione e non del promemoria — il promemoria è
 * una data in cui farsi avvisare, questa è uno stato — anche se nel modulo la
 * casella sta lì accanto, che è dove uno la cerca.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lavorazioni', function (Blueprint $table) {
            $table->boolean('da_programmare')->default(false)->after('confermata');
        });
    }

    public function down(): void
    {
        Schema::table('lavorazioni', function (Blueprint $table) {
            $table->dropColumn('da_programmare');
        });
    }
};
