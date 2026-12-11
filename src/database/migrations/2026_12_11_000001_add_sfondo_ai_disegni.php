<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le pagine per appunti: un foglio bianco, a righe, a quadretti o a puntini,
 * che sta fra i disegni del cantiere come una tavola.
 *
 * Nullo su tutte le tavole caricate, ed è quello che le distingue: una pagina
 * di appunti è un PDF che ha scritto il server, e `sfondo` dice quale foglio
 * ci ha stampato. Serve a rifarlo quando si cambia sfondo — vedi
 * `Disegno::eFoglio()` e `FoglioAppunti`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('disegni', function (Blueprint $table) {
            $table->string('sfondo', 12)->nullable()->after('formato');
        });
    }

    public function down(): void
    {
        Schema::table('disegni', function (Blueprint $table) {
            $table->dropColumn('sfondo');
        });
    }
};
