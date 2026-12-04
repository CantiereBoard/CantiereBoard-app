<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le schede II-2 del fascicolo dell'opera: gli adeguamenti delle misure di un
 * intervento di manutenzione quando l'opera realizzata cambia rispetto alla
 * scheda II-1 (docs/psc.md, «Le schede II-2»).
 *
 * Una colonna JSON sull'intervento e non una tabella: un adeguamento non vive
 * senza il suo intervento, si scrive e si stampa con lui, e si sposta con il
 * cantiere e se ne va con lui senza codice in più. Ogni elemento è
 * {data, punto, modifica, dotazione, ausiliarie, autore}.
 *
 * Non sta fra i campi che una voce copia (FormaDiVoce::CONTENUTO): gli
 * adeguamenti sono di quell'opera, e non devono arrivare in libreria né nel
 * fascicolo di un altro cantiere che prende la voce.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('voci_piano', function (Blueprint $table) {
            $table->json('adeguamenti')->nullable()->after('campi');
        });
    }

    public function down(): void
    {
        Schema::table('voci_piano', function (Blueprint $table) {
            $table->dropColumn('adeguamenti');
        });
    }
};
