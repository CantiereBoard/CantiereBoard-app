<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chi ha caricato il disegno.
 *
 * Su un cantiere le tavole arrivano da più mani — il progettista, il direttore
 * lavori, l'impresa che manda il particolare costruttivo — e davanti a due
 * revisioni della stessa pianta la prima domanda è «questa chi l'ha messa?».
 * La data da sola non basta a rispondere.
 *
 * Nullable come per le note: un utente si può eliminare, il suo disegno no —
 * sparirebbe un pezzo del fascicolo del cantiere. Resta senza firma.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('disegni', function (Blueprint $table) {
            $table->foreignId('user_id')
                ->nullable()
                ->after('cantiere_id')
                ->constrained('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('disegni', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_id');
        });
    }
};
