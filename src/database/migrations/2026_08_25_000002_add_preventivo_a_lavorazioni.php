<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Una lavorazione compresa in un preventivo a forfait.
 *
 * Le due strade per dire quanto vale una lavorazione sono alternative, mai
 * insieme:
 *
 * - `importo` — quella lavorazione costa quella cifra;
 * - `preventivo_id` — quella lavorazione è **dentro** un forfait già pattuito,
 *   e una cifra sua non ce l'ha per costruzione.
 *
 * ## Perché l'esclusività non è un CHECK
 *
 * Sarebbe il posto giusto — le altre invarianti delle lavorazioni (date
 * appaiate, avanzamento fra 0 e 100) stanno lì proprio perché valgono anche per
 * chi scrive da console. Ma MariaDB rifiuta un CHECK su una colonna coinvolta
 * in una foreign key con `ON DELETE SET NULL`:
 *
 * ```
 * SQLSTATE[HY000]: General error: 1901 Function or expression 'preventivo_id'
 * cannot be used in the CHECK clause of `lavorazioni_importo_o_forfait`
 * ```
 *
 * Delle due condizioni si tiene la foreign key, perché è quella che protegge i
 * dati: senza, eliminare un preventivo lascerebbe le lavorazioni a puntare a un
 * accordo che non c'è più. L'esclusività la fa rispettare il modello — vedi il
 * `saving` su `Lavorazione` — che copre ogni strada che passa da Eloquent,
 * console e importazioni comprese; resta scoperto il solo SQL scritto a mano.
 *
 * `nullOnDelete` e non `cascadeOnDelete`: cancellare un preventivo non deve
 * cancellare le lavorazioni: quelle restano, il lavoro è ancora da fare. Perdono
 * il collegamento e tornano a essere lavorazioni senza importo — che è
 * esattamente ciò che sono diventate.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Una versione precedente di questa migrazione aggiungeva la colonna e
        // poi falliva sul CHECK: dove è già successo la colonna c'è, ma la
        // migrazione non risulta eseguita. Senza questa guardia il prossimo
        // avvio si fermerebbe su «Duplicate column name», e l'entrypoint del
        // container lancia `migrate --force` a ogni riavvio.
        if (Schema::hasColumn('lavorazioni', 'preventivo_id')) {
            return;
        }

        Schema::table('lavorazioni', function (Blueprint $table) {
            $table->foreignId('preventivo_id')
                ->nullable()
                ->after('importo')
                ->constrained('preventivi')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('lavorazioni', function (Blueprint $table) {
            $table->dropConstrainedForeignId('preventivo_id');
        });
    }
};
