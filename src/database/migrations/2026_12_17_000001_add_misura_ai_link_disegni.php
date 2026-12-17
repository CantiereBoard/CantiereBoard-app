<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Se chi riceve un link a una tavola può misurare.
 *
 * Il metro era sempre lì, in una barra sopra la tavola: sul telefono quella
 * barra rubava spazio al disegno anche a chi doveva solo guardare. Ora è una
 * scelta di chi manda il link, e il pulsante — quando c'è — sta in un angolo
 * sopra la tavola.
 *
 * Spento di base per i link nuovi, acceso per quelli già mandati: chi li ha
 * ricevuti il metro lo aveva, e toglierglielo senza che nessuno l'abbia
 * deciso sarebbe una sorpresa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('link_disegni', function (Blueprint $table) {
            $table->boolean('misura')->default(false)->after('interruttori');
        });

        DB::table('link_disegni')->update(['misura' => true]);
    }

    public function down(): void
    {
        Schema::table('link_disegni', function (Blueprint $table) {
            $table->dropColumn('misura');
        });
    }
};
