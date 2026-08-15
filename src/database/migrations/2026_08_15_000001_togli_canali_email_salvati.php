<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * L'email smette di essere un canale che si aggiunge.
 *
 * Per qualche giorno è stata nell'elenco dei tipi aggiungibili, e chi l'ha
 * aggiunta ha una riga in `canali_notifica`. Ora è un canale **sempre
 * presente**, senza riga: chi ha quella riga riceverebbe ogni promemoria due
 * volte — una dal ciclo dei canali salvati e una da quello degli impliciti.
 *
 * Le righe si eliminano e non si convertono: non c'è niente da conservare, la
 * configurazione dell'email è l'indirizzo dell'account e quello resta dov'è.
 *
 * Non c'è un `down()` che le riporti indietro, e non sarebbe giusto: tornare
 * alla versione precedente significa tornare a un elenco dove l'email si
 * aggiunge, e chi la vuole la riaggiunge in due clic.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('canali_notifica')->where('tipo', 'email')->delete();
    }

    public function down(): void
    {
        // Niente: vedi sopra.
    }
};
