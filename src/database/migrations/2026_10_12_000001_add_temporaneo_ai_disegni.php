<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un disegno si può aprire senza tenerlo.
 *
 * Capita di ricevere una tavola e volerla solo guardare — è quella giusta? cosa
 * c'è su quel livello? — senza che finisca fra i disegni del cantiere, dove poi
 * qualcuno la scambia per la revisione buona. Un disegno temporaneo passa dalla
 * stessa strada di tutti gli altri, conversione compresa, ma è una riga
 * marcata: la vede solo chi l'ha aperta, non compare in nessun elenco, e se ne
 * va con il suo file quando la si chiude.
 *
 * È una colonna e non una tabella a parte perché finché è aperto è un disegno
 * come gli altri — livelli, misure, appunti — e «salvarlo» deve voler dire
 * togliere un segno, non ricopiare tutto da un'altra parte.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('disegni', function (Blueprint $table) {
            $table->boolean('temporaneo')->default(false)->after('calibrazione');
        });
    }

    public function down(): void
    {
        Schema::table('disegni', function (Blueprint $table) {
            $table->dropColumn('temporaneo');
        });
    }
};
