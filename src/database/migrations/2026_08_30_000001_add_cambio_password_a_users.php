<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «Questa persona deve cambiare la password prima di fare altro.»
 *
 * Serve perché le regole sulle password si sono irrigidite, e le password già
 * in uso **non si possono controllare**: sono conservate come hash, che è tutto
 * il senso di conservarle così. Non c'è modo di sapere quali fossero deboli, e
 * l'unica risposta onesta è chiederlo a tutti una volta sola.
 *
 * Per questo la migrazione accende il flag su **ogni utente esistente**: al
 * prossimo accesso ognuno passa da una schermata che gli fa scegliere una
 * password nuova, con le regole di adesso. Chi ne aveva già una robusta
 * riscriverà qualcosa di equivalente e non ci perderà nulla; chi ne aveva una
 * debole è il motivo per cui si fa.
 *
 * Gli utenti creati da qui in avanti nascono con il flag spento: la loro
 * password è già stata scelta con le regole nuove.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('deve_cambiare_password')->default(false)->after('password');
        });

        // Tutti quelli che c'erano prima di questa riga.
        DB::table('users')->update(['deve_cambiare_password' => true]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('deve_cambiare_password');
        });
    }
};
