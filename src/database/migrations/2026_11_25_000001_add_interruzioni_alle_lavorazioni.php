<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le interruzioni di una lavorazione: il ponteggio che resta su mentre il
 * cappotto aspetta la stagione, l'intonaco fermo finché non asciuga il
 * massetto, l'impresa che va via due settimane e poi torna.
 *
 * Restano **sulla stessa riga** del diagramma — è la stessa lavorazione, fatta
 * a pezzi — e quindi non sono lavorazioni a sé: sono buchi dentro una barra.
 *
 * Si salvano come **scostamenti dal giorno di inizio** (`[{dal, giorni}]`),
 * non come date. Le date di una lavorazione si spostano in parecchi posti con
 * un solo `UPDATE … DATE_ADD` — lo slittamento lungo le dipendenze, il «fissa
 * inizio» di un diagramma a giorni relativi — e con le date assolute ognuno di
 * quei posti avrebbe dovuto ricordarsi anche delle pause, riga per riga in PHP.
 * Con gli scostamenti una barra che si sposta si porta dietro le sue pause da
 * sola; solo chi tira il bordo sinistro deve ricalcolarle (vedi
 * `LavorazioneController::valida()`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lavorazioni', function (Blueprint $table) {
            $table->json('interruzioni')->nullable()->after('data_fine');
        });
    }

    public function down(): void
    {
        Schema::table('lavorazioni', function (Blueprint $table) {
            $table->dropColumn('interruzioni');
        });
    }
};
