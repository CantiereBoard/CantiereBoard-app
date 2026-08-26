<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le pratiche che si vogliono vedere nel diagramma.
 *
 * Il fascicolo amministrativo e il programma lavori raccontano lo stesso
 * cantiere da due parti: il permesso di costruire è la data da cui si può
 * cominciare, la fine lavori quella entro cui si deve finire. Chi guarda il
 * Gantt per capire se si è in ritardo quelle date le ha in testa comunque, e
 * finora doveva ricopiarsele a mano come milestone — con il risultato che la
 * copia e l'originale divergevano alla prima variante.
 *
 * ## Perché una scelta e non tutte
 *
 * Un fascicolo lungo ha dieci pratiche, e nove sono adempimenti che al
 * diagramma non dicono niente (l'integrazione documentale, la comunicazione di
 * inizio lavori, la voltura). Mostrarle tutte riempirebbe il Gantt di rombi
 * fino a rendere illeggibili le lavorazioni vere, che sono il motivo per cui lo
 * si guarda. Chi registra la pratica sa se è una data che scandisce il cantiere
 * o un passaggio d'ufficio: la spunta chiede quello.
 *
 * ## Perché false di serie
 *
 * Le pratiche già registrate non devono comparire nel diagramma da sole: chi
 * apre la pianificazione domani mattina troverebbe righe che non ha messo lui e
 * non saprebbe da dove tirarle via.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pratiche_edilizie', function (Blueprint $table) {
            $table->boolean('mostra_nel_gantt')->default(false)->after('data');
        });
    }

    public function down(): void
    {
        Schema::table('pratiche_edilizie', function (Blueprint $table) {
            $table->dropColumn('mostra_nel_gantt');
        });
    }
};
