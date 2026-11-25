<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gli appunti scritti sopra una foto: tratti a mano, testi e quote.
 *
 * Una colonna sulle due tabelle di foto del cantiere, come le etichette, e non
 * una tabella a parte. Gli appunti di una foto sono uno solo — il foglio che le
 * sta sopra — e non hanno senso senza di lei: stando sulla sua riga se ne
 * vanno quando la foto se ne va, da qualunque strada ci si arrivi (la nota
 * cancellata, il verbale eliminato, il cantiere intero), senza che ognuna di
 * quelle strade debba ricordarsene. Una tabella polimorfa avrebbe voluto dire
 * insegnarlo a tutte, e la prima dimenticata avrebbe lasciato appunti di foto
 * che non esistono più.
 *
 * Dentro c'è il formato del foglio — vedi `FotografieController::validaAppunti()`
 * — in **pixel della foto**: restano al loro posto a qualunque grandezza la
 * foto venga mostrata, ed è lo stesso ragionamento delle coordinate del
 * disegno per gli appunti sulle tavole.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['allegati', 'foto_verbale'] as $tabella) {
            Schema::table($tabella, function (Blueprint $table) {
                $table->json('appunti')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['allegati', 'foto_verbale'] as $tabella) {
            Schema::table($tabella, function (Blueprint $table) {
                $table->dropColumn('appunti');
            });
        }
    }
};
