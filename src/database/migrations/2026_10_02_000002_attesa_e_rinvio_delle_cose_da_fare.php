<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Due modi di togliere una cosa da fare dalla testa senza dichiararla fatta.
 *
 * Fino a ieri una voce aveva due stati soli: aperta o fatta. Ma una lista di
 * cantiere si riempie di voci che **non dipendono più da chi le ha scritte**, e
 * restare in cima non le fa avanzare di un giorno — anzi, coprono quelle su cui
 * si può fare qualcosa, e a furia di scorrerle si smette di leggere l'elenco.
 *
 * **`in_attesa_dal`** — la palla è a qualcun altro. Si è chiesto il preventivo,
 * mandata la mail, aperta la pratica: adesso si aspetta. La voce esce dalle
 * priorità e sta in disparte finché non arriva la risposta, che è un momento
 * che nessuna data sa prevedere: la toglie di lì una persona, quando il
 * riscontro arriva. Si tiene **da quando**, non un sì/no, perché «in attesa da
 * tre settimane» è l'informazione che fa prendere il telefono.
 *
 * **`nascosta_fino_al`** — adesso non serve guardarla. Il sopralluogo è a
 * novembre, il materiale arriva lunedì: la voce sparisce e **torna da sola**
 * quel giorno, nello stato esatto in cui era. Non serve nessun lavoro
 * pianificato che la risvegli: la data si confronta con oggi, e il giorno in
 * cui arriva la voce è di nuovo lì. Una data e non un numero di giorni, perché
 * in cantiere si ragiona per date — «dopo il getto», «quando torna da ferie» —
 * e un «fra 10 giorni» va ricalcolato ogni volta che lo si guarda.
 *
 * Le due cose convivono: una voce può essere in attesa di un riscontro **e**
 * nascosta fino alla data in cui ha senso sollecitare.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cose_da_fare', function (Blueprint $table) {
            $table->timestamp('in_attesa_dal')->nullable()->after('priorita');
            $table->date('nascosta_fino_al')->nullable()->after('in_attesa_dal');
        });
    }

    public function down(): void
    {
        Schema::table('cose_da_fare', function (Blueprint $table) {
            $table->dropColumn(['in_attesa_dal', 'nascosta_fino_al']);
        });
    }
};
