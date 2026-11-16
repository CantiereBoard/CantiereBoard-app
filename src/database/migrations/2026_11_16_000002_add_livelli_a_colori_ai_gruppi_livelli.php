<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * I livelli che restano a colori quando il gruppo mostra la tavola in grigi o
 * in monocromo.
 *
 * È il modo di far saltare all'occhio un impianto su una pianta tutta grigia:
 * il resto fa da sfondo, quello che interessa resta del suo colore. Un elenco
 * di nomi, come `livelli`; vuoto o assente vuol dire che il modo dei colori
 * vale per tutti.
 *
 * Una migrazione a sé e non una colonna in più in quella delle trasparenze:
 * quella può essere già stata applicata, e cambiarla non la rifarebbe.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gruppi_livelli', function (Blueprint $table) {
            $table->json('livelli_a_colori')->nullable()->after('colori');
        });
    }

    public function down(): void
    {
        Schema::table('gruppi_livelli', function (Blueprint $table) {
            $table->dropColumn('livelli_a_colori');
        });
    }
};
