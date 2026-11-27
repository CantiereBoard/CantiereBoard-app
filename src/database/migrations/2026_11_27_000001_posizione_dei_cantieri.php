<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dove sta il cantiere, in coordinate: latitudine e longitudine in gradi
 * decimali (WGS84, quelle del GPS e di OpenStreetMap).
 *
 * Servono alla pagina «Sono in cantiere», che con la posizione del telefono
 * mette in cima il cantiere davanti a cui si è. L'indirizzo non basta: va
 * bene da stampare, ma per trasformarlo in un punto servirebbe un servizio
 * esterno a cui mandarlo, e un cantiere in campagna spesso un civico non ce
 * l'ha.
 *
 * Sette decimali sono un centimetro: più di quanto serva, ma è la precisione
 * con cui il GPS e la mappa le danno, e arrotondarle vorrebbe dire scegliere
 * per l'utente.
 *
 * Colonne sulla riga del cantiere: se ne vanno con lui e lo seguono quando
 * cambia studio, senza che nessuno debba ricordarsene.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cantieri', function (Blueprint $table) {
            $table->decimal('latitudine', 10, 7)->nullable()->after('comune');
            $table->decimal('longitudine', 10, 7)->nullable()->after('latitudine');
        });
    }

    public function down(): void
    {
        Schema::table('cantieri', function (Blueprint $table) {
            $table->dropColumn(['latitudine', 'longitudine']);
        });
    }
};
