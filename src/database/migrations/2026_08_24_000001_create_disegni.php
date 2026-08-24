<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * I disegni di un cantiere: piante, sezioni, particolari.
 *
 * Due file per ogni riga, e non è una duplicazione.
 *
 * `file_path` è quello che è stato caricato — il DWG che arriva dal progettista
 * — e si scarica tale e quale: è il documento, ed è quello che si rimanda per
 * email o si apre in CAD. `dxf_path` è il file che il visualizzatore legge nel
 * browser: un DXF derivato, normalizzato, che si può rigenerare in qualsiasi
 * momento dall'originale. Se un domani il visualizzatore cambia, si rifà quello
 * e l'originale non si tocca.
 *
 * `layers` conserva lo stato dei livelli **com'era nel file**: quali erano
 * spenti, quali congelati, di che colore. Serve perché il DXF derivato viene
 * riscritto con tutti i livelli accesi — altrimenti quelli congelati non
 * verrebbero nemmeno caricati dal visualizzatore e non ci sarebbe modo di
 * scongelarli — e senza questa colonna si perderebbe l'impostazione che il
 * progettista aveva dato al disegno.
 *
 * Niente organization_id: il disegno appartiene al cantiere, che è l'entità
 * condivisa e porta già il tenant. Chi vede il cantiere vede i suoi disegni,
 * esattamente come per i diagrammi di Gantt.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('disegni', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cantiere_id')->constrained('cantieri')->cascadeOnDelete();

            // Il nome che compare nell'elenco. Si propone quello del file senza
            // estensione, ma «Pianta piano terra» dice molto più di «TAV03.dwg».
            $table->string('nome', 255);
            $table->text('descrizione')->nullable();

            // 'dwg' oppure 'dxf': quale dei due è stato caricato. Serve
            // all'interfaccia (l'icona, il nome del pulsante di scaricamento) e
            // a sapere se il DXF derivato è una conversione o una copia
            // normalizzata dell'originale.
            $table->string('formato', 8);

            $table->string('file_path');
            $table->string('nome_file');
            $table->unsignedBigInteger('dimensione')->nullable();

            // Il derivato per il browser. Nullable perché un giorno potrebbe
            // essere rigenerato e mancare per un istante, non perché possa
            // esistere un disegno senza.
            $table->string('dxf_path')->nullable();

            $table->json('layers')->nullable();

            $table->timestamps();

            // L'elenco si legge sempre per cantiere, dal più recente.
            $table->index(['cantiere_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('disegni');
    }
};
