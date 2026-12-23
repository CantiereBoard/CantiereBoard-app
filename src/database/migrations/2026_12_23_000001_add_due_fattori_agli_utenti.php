<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La verifica in due passaggi: oltre alla password, un codice di sei cifre
 * che un'app sul telefono (Aegis, FreeOTP, 2FAS…) rifà ogni trenta secondi.
 *
 * Quattro colonne sugli utenti e non una tabella a parte: un utente ha al più
 * un secondo fattore, e una riga in più da tenere allineata con l'utente è
 * una cosa in più che lo spostamento fra studi e l'eliminazione devono sapere.
 * Sulle colonne dell'utente viaggiano con lui senza che nessuno ci pensi.
 *
 * - `due_fattori_segreto`: il seme da cui l'app e il server ricavano lo stesso
 *   codice. Cifrato con la APP_KEY (cast `encrypted`): chi legge un dump del
 *   database non deve potersi rifare i codici. È `text` perché cifrato è
 *   molto più lungo dei 32 caratteri del seme.
 * - `due_fattori_attivo_dal`: null mentre la si sta preparando (il seme c'è,
 *   ma l'utente non ha ancora dimostrato di averlo nell'app). Solo con questa
 *   data piena l'accesso chiede il codice: un'attivazione lasciata a metà non
 *   deve chiudere fuori nessuno.
 * - `due_fattori_ultimo_passo`: l'intervallo di trenta secondi dell'ultimo
 *   codice accettato. Un codice già usato non vale una seconda volta, nemmeno
 *   nei trenta secondi in cui sarebbe ancora giusto: chi lo legge da sopra la
 *   spalla o lo intercetta arriva sempre dopo.
 * - `due_fattori_riserva`: gli hash dei codici di riserva, per chi perde il
 *   telefono. Ognuno vale una volta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('due_fattori_segreto')->nullable();
            $table->timestamp('due_fattori_attivo_dal')->nullable();
            $table->unsignedBigInteger('due_fattori_ultimo_passo')->nullable();
            $table->text('due_fattori_riserva')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['due_fattori_segreto', 'due_fattori_attivo_dal', 'due_fattori_ultimo_passo', 'due_fattori_riserva']);
        });
    }
};
