<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * I testi lunghi della libreria e dei piani passano da TEXT a MEDIUMTEXT.
 *
 * La validazione conta caratteri (fino a 50.000 per le misure), TEXT tiene
 * 65.535 byte: con le lettere accentate, i simboli e gli emoji che un testo
 * incollato da Word si porta dietro, un testo dentro il limite superava la
 * colonna e MariaDB lo rifiutava con un 500. MEDIUMTEXT tiene 16 MB, e il
 * limite torna a essere quello che la validazione dice.
 */
return new class extends Migration
{
    /** Le colonne, per tabella. */
    private const COLONNE = [
        'voci_libreria' => ['descrizione', 'altri_rischi', 'misure'],
        'voci_piano' => ['descrizione', 'altri_rischi', 'misure'],
    ];

    public function up(): void
    {
        foreach (self::COLONNE as $tabella => $colonne) {
            Schema::table($tabella, function (Blueprint $table) use ($colonne) {
                foreach ($colonne as $colonna) {
                    $table->mediumText($colonna)->nullable()->change();
                }
            });
        }

        Schema::table('testi_studio_sicurezza', function (Blueprint $table) {
            $table->mediumText('testo')->change();
        });
    }

    /** Un testo oltre i 65.535 byte scritto nel frattempo fa fallire il ritorno. */
    public function down(): void
    {
        foreach (self::COLONNE as $tabella => $colonne) {
            Schema::table($tabella, function (Blueprint $table) use ($colonne) {
                foreach ($colonne as $colonna) {
                    $table->text($colonna)->nullable()->change();
                }
            });
        }

        Schema::table('testi_studio_sicurezza', function (Blueprint $table) {
            $table->text('testo')->change();
        });
    }
};
