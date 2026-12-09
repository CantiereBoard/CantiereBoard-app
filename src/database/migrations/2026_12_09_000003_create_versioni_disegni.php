<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le versioni di una tavola: la stessa pianta, ridisegnata.
 *
 * Finora una tavola aggiornata era un disegno nuovo, e tutto quello che ci
 * stava sopra — appunti, inquadrature, gruppi, punti delle foto, link mandati
 * all'impresa — restava sulla vecchia. Ma se la revisione nasce dallo stesso
 * file di CAD, con la stessa origine, la stessa scala e la stessa unità, quel
 * lavoro vale ancora: gli appunti stanno in coordinate del disegno, e cadono
 * nello stesso punto anche sulla revisione.
 *
 * ## La versione attuale resta sulla riga del disegno
 *
 * `disegni` continua a descrivere la versione che si guarda — file, derivato,
 * livelli, formato — e qui vanno solo le **precedenti**: quando ne arriva una
 * nuova, quella attuale si sposta qui e la nuova prende il suo posto. Tutto
 * quello che già legge un disegno (esportazione, metro, PDF e DXF degli
 * appunti, pagina pubblica) continua a leggere la versione attuale senza
 * sapere che le versioni esistono.
 *
 * `disegni.versione` è il numero di quella attuale, `versione_del` quando è
 * stata caricata (null per la prima: vale `created_at`).
 *
 * ## File
 *
 * Ogni versione porta i suoi due file, l'originale e il derivato: vanno
 * cancellati con il disegno e con il cantiere, contati nello spazio occupato
 * ed esportati (vedi `Disegno::eliminaConIFile`, `EliminazioneCantiere`,
 * `SpazioOccupato`, `EsportazioneCantiere`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('disegni', function (Blueprint $table) {
            $table->unsignedInteger('versione')->default(1)->after('temporaneo');
            $table->timestamp('versione_del')->nullable()->after('versione');
        });

        Schema::create('versioni_disegni', function (Blueprint $table) {
            $table->id();
            $table->foreignId('disegno_id')->constrained('disegni')->cascadeOnDelete();
            $table->unsignedInteger('numero');

            // Chi l'aveva caricata: resta senza firma se l'utente se ne va.
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();

            // Le stesse colonne del disegno, con lo stesso significato.
            $table->string('formato', 10);
            $table->string('file_path');
            $table->string('nome_file');
            $table->unsignedBigInteger('dimensione')->nullable();
            $table->string('dxf_path')->nullable();
            $table->json('layers')->nullable();

            // Quando era stata caricata, che non è quando è diventata vecchia.
            $table->timestamp('caricata_il')->nullable();

            $table->timestamps();

            $table->unique(['disegno_id', 'numero']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('versioni_disegni');

        Schema::table('disegni', function (Blueprint $table) {
            $table->dropColumn(['versione', 'versione_del']);
        });
    }
};
