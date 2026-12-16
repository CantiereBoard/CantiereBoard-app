<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * I livelli che chi riceve un link può accendere e spegnere da sé.
 *
 * Il link resta «guarda questo»: chi lo manda sceglie la vista. Ma ci sono
 * tavole in cui l'impresa deve poter togliere l'arredo per leggere le quote, o
 * accendere l'impianto solo quando le serve, e mandare tre link diversi per
 * la stessa pianta è peggio che lasciarle due interruttori. Quali, lo decide
 * chi crea il link, e lo cambia dall'elenco dei link senza cambiare indirizzo.
 *
 * Nomi di livello e non id: i livelli non hanno id, vivono nel file, e un nome
 * che una versione nuova non ha più semplicemente non mostra l'interruttore.
 * Null — come per un link creato prima — vuol dire nessun interruttore.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('link_disegni', function (Blueprint $table) {
            $table->json('interruttori')->nullable()->after('lucidi');
        });
    }

    public function down(): void
    {
        Schema::table('link_disegni', function (Blueprint $table) {
            $table->dropColumn('interruttori');
        });
    }
};
