<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Il modulo fotografie: i punti sulle tavole e quello che serve alla cronologia.
 *
 * **I punti** stanno su un disegno, in coordinate del disegno — le stesse del
 * CAD e dei tratti degli appunti — così restano al loro posto a qualunque
 * ingrandimento. Le foto di un punto non hanno una tabella loro: sono
 * `allegati` come quelle delle note e delle cose da fare, con lo stesso
 * caricamento, lo stesso controllo di accesso e la stessa pulizia dei file.
 * Una tabella a parte avrebbe voluto dire un secondo modo di fare tutto
 * questo, e la cronologia avrebbe dovuto leggerle tutte e due.
 *
 * L'**anteprima** è un ritaglio della tavola attorno al punto, fotografato dal
 * browser quando il punto si posa: è quello che la cronologia mostra accanto
 * alla foto. Non si ricava dalla miniatura del disegno, che è un'inquadratura
 * qualsiasi scelta da qualcuno e non sa dove stia il punto.
 *
 * Due colonne nuove sugli allegati e sulle foto dei verbali, che sono le due
 * tabelle di foto del cantiere:
 *
 * - `scattata_il`: quando è stata scattata, dall'EXIF; se l'EXIF non c'è, il
 *   momento del caricamento. La cronologia ordina su questa, perché una foto
 *   caricata la sera racconta la mattina.
 * - `etichette`: le parole con cui ritrovarla, scritte a mano. JSON e non una
 *   tabella: sono poche per foto, se ne vanno con la foto, e si filtrano nella
 *   pagina.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('punti_foto', function (Blueprint $table) {
            $table->id();
            // Il cantiere ripetuto accanto al disegno: la cronologia legge i
            // punti di un cantiere senza passare dai suoi disegni.
            $table->foreignId('cantiere_id')->constrained('cantieri')->cascadeOnDelete();
            $table->foreignId('disegno_id')->constrained('disegni')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->double('x');
            $table->double('y');
            $table->string('titolo', 160)->nullable();
            $table->string('anteprima_path')->nullable();
            $table->timestamps();

            $table->index(['disegno_id']);
        });

        foreach (['allegati', 'foto_verbale'] as $tabella) {
            Schema::table($tabella, function (Blueprint $table) {
                $table->dateTime('scattata_il')->nullable();
                $table->json('etichette')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['allegati', 'foto_verbale'] as $tabella) {
            Schema::table($tabella, function (Blueprint $table) {
                $table->dropColumn(['scattata_il', 'etichette']);
            });
        }

        Schema::dropIfExists('punti_foto');
    }
};
