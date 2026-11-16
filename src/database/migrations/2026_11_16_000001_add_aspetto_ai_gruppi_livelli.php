<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un gruppo di livelli ricorda anche COME si guardano, non solo quali.
 *
 * `trasparenze` dice quanto è trasparente ciascun livello, in percentuale —
 * {"ARREDI": 60, "RILIEVO": 80} — e solo per quelli che non sono pieni: un
 * livello che non compare è opaco. È il modo di tenere sullo sfondo il rilievo
 * o gli arredi mentre si guarda l'impianto, senza spegnerli e perdere il
 * riferimento.
 *
 * `colori` è il modo di colorare tutto il disegno: come nel file, in scala di
 * grigi o in monocromo. Sta sul gruppo e non sull'utente perché va con quello
 * che il gruppo fa vedere: «Elettrico» si guarda bene col resto in grigio, una
 * tavola da stampare in monocromo.
 *
 * I gruppi che ci sono già restano come erano: nessuna trasparenza, colori
 * originali.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gruppi_livelli', function (Blueprint $table) {
            $table->json('trasparenze')->nullable()->after('livelli');
            $table->string('colori', 12)->default('originali')->after('trasparenze');
        });
    }

    public function down(): void
    {
        Schema::table('gruppi_livelli', function (Blueprint $table) {
            $table->dropColumn(['trasparenze', 'colori']);
        });
    }
};
