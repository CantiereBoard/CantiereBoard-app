<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Scala temporale del diagramma: date reali oppure giorni relativi.
 *
 * Un cronoprogramma preliminare, o quello allegato al piano di sicurezza, serve
 * a far vedere la sequenza e le sovrapposizioni delle lavorazioni quando la
 * data di apertura del cantiere non è ancora nota. Chiedere date vere in quel
 * momento costringe a inventarle, e a rifarle tutte quando la data arriva.
 *
 * ## Come è realizzata
 *
 * Le lavorazioni continuano a portare date vere anche nei diagrammi relativi:
 * ciò che cambia è solo il punto di riferimento. `data_zero` è il giorno che
 * l'interfaccia chiama "Giorno 1"; tutto il resto viene mostrato come distanza
 * da lì.
 *
 * Non ci sono colonne di offset sulle lavorazioni, e non è una scorciatoia:
 *
 *  - dipendenze, propagazione degli spostamenti, durate e sovrapposizioni
 *    continuano a funzionare senza sapere nulla della scala;
 *  - quando la data di inizio diventa nota, **fissarla è una traslazione**:
 *    si sposta `data_zero` sulla data vera, si spostano tutte le lavorazioni
 *    della stessa quantità e il piano diventa reale senza essere rifatto.
 */
return new class extends Migration
{
    /**
     * Ancora convenzionale dei diagrammi relativi già esistenti (nessuno, per
     * ora) e di quelli creati senza indicarne una. È una data qualunque: non
     * viene mai mostrata, conta solo come origine delle distanze.
     */
    private const ANCORA = '2000-01-03';   // un lunedì, così "Giorno 1" apre la settimana

    public function up(): void
    {
        Schema::table('gantt', function (Blueprint $table) {
            // 'reale' = date di calendario; 'relativa' = giorni a partire da 1.
            $table->string('scala', 10)->default('reale')->after('nome');

            // Il giorno che vale "Giorno 1". Serve solo alla scala relativa,
            // ma resta valorizzato anche dopo la conversione a reale: è la
            // memoria di quando comincia il piano.
            $table->date('data_zero')->nullable()->after('scala');
        });

        // I diagrammi esistenti sono tutti a date reali: nessun dato cambia.
        DB::table('gantt')->whereNull('data_zero')->where('scala', 'relativa')
            ->update(['data_zero' => self::ANCORA]);
    }

    public function down(): void
    {
        Schema::table('gantt', function (Blueprint $table) {
            $table->dropColumn(['scala', 'data_zero']);
        });
    }
};
