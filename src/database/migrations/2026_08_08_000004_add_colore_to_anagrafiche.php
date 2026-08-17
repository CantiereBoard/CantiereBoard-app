<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Colore identificativo di imprese e artigiani.
 *
 * Serve al modulo gantt per dipingere le lavorazioni assegnate: in un diagramma
 * con decine di barre il colore è il modo più rapido per capire a colpo d'occhio
 * chi sta facendo cosa. È l'unica cosa che le `companies` di BuntGant avevano e
 * che le anagrafiche di CantiereBoard non avevano già.
 *
 * Sta sulle anagrafiche condivise e non nel modulo perché è una proprietà
 * dell'impresa, non della pianificazione: resta sensata anche a modulo spento.
 */
return new class extends Migration
{
    /** Grigio-azzurro neutro, lo stesso default che usava BuntGant. */
    private const COLORE_DEFAULT = '#4a7788';

    public function up(): void
    {
        foreach (['imprese', 'artigiani'] as $tabella) {
            Schema::table($tabella, function (Blueprint $table) {
                $table->string('colore', 7)->default(self::COLORE_DEFAULT);
            });
        }
    }

    public function down(): void
    {
        foreach (['imprese', 'artigiani'] as $tabella) {
            Schema::table($tabella, function (Blueprint $table) {
                $table->dropColumn('colore');
            });
        }
    }
};
