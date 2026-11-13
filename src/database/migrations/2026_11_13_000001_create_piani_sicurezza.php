<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Il modulo PSC e fascicolo: i piani dei cantieri, la libreria dello studio e
 * le revisioni emesse.
 *
 * ## Un piano, due specie
 *
 * PSC e fascicolo dell'opera hanno la stessa forma — dei capitoli di testi
 * ricorrenti, un elenco di voci con i loro rischi (le lavorazioni del PSC, gli
 * interventi di manutenzione del fascicolo), delle revisioni — e cambiano solo
 * i capitoli e i campi propri di ciascuna voce, che stanno in config/psc.php.
 * Due serie di tabelle identiche resterebbero identiche finché qualcuno non ne
 * aggiorna una sola. Un piano per specie e per cantiere: le versioni successive
 * dello stesso documento sono revisioni, non piani nuovi.
 *
 * ## I rischi non sono una tabella
 *
 * L'elenco dei rischi è sempre lo stesso ed è nel catalogo (config/psc.php):
 * le voci lo citano per chiave in una colonna JSON — {"caduta_alto": 3} — e non
 * per id. Così una lavorazione presa dal PSC di un altro cantiere, o un
 * cantiere che cambia studio con chi lo possiede, porta con sé rischi che
 * significano la stessa cosa dappertutto.
 *
 * ## Il testo di una sezione, a tre livelli
 *
 * Catalogo, studio, cantiere: il piano tiene in `sezioni` solo i testi che il
 * cantiere ha riscritto, e le risposte alle domande del contesto («ci sono linee
 * aeree?»). Tutto il resto lo prende dallo studio (`testi_studio_sicurezza`) o,
 * se lo studio non l'ha riscritto, dal catalogo. Migliorare un testo nella
 * libreria migliora tutti i piani in bozza che non l'hanno toccato, ed è
 * proprio quello che si vuole dalle parti che si ripetono.
 *
 * Le voci invece si COPIANO: una lavorazione presa dalla libreria diventa del
 * cantiere e si adatta lì. `voce_libreria_id` ricorda da dove è venuta, per
 * poterla riportare in libreria corretta.
 *
 * ## Le revisioni non sono file
 *
 * Una revisione congela il documento così com'era al momento dell'emissione:
 * testi risolti, voci, anagrafica. Lo tiene in `contenuto` come JSON e il PDF o
 * il Word si rifanno da lì a richiesta, uguali ogni volta. Niente file sul
 * disco vuol dire niente da cancellare con il cantiere e niente da copiare
 * spostando un utente: le righe se ne vanno e si spostano con le foreign key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voci_libreria', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            // 'psc' (una lavorazione tipo) o 'fascicolo' (un intervento di
            // manutenzione tipo).
            $table->string('tipo', 20);
            // Un raggruppamento libero per ritrovarle in un elenco lungo:
            // «Demolizioni», «Coperture», «Impianti».
            $table->string('categoria', 80)->nullable();
            $table->string('nome');
            $table->text('descrizione')->nullable();
            $table->json('rischi')->nullable();
            $table->text('altri_rischi')->nullable();
            $table->text('misure')->nullable();
            $table->json('campi')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['organization_id', 'tipo']);
        });

        Schema::create('testi_studio_sicurezza', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            // «psc.premessa», «fascicolo.premessa», «rischio.caduta_alto».
            $table->string('chiave', 80);
            $table->text('testo');
            $table->timestamps();

            $table->unique(['organization_id', 'chiave']);
        });

        Schema::create('piani_sicurezza', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cantiere_id')->constrained('cantieri')->cascadeOnDelete();
            $table->string('tipo', 20);
            // I dati che il cantiere non ha già: durata, importo, uomini-giorno,
            // responsabile dei lavori; per il fascicolo le righe delle schede
            // II-3 e III.
            $table->json('dati')->nullable();
            // Solo quello che il cantiere ha scritto o risposto: il resto viene
            // dallo studio o dal catalogo.
            $table->json('sezioni')->nullable();
            // Le misure di un rischio riscritte per questo cantiere.
            $table->json('testi_rischi')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['cantiere_id', 'tipo']);
        });

        Schema::create('voci_piano', function (Blueprint $table) {
            $table->id();
            $table->foreignId('piano_sicurezza_id')->constrained('piani_sicurezza')->cascadeOnDelete();
            $table->unsignedSmallInteger('ordine')->default(0);
            $table->string('nome');
            $table->text('descrizione')->nullable();
            $table->json('rischi')->nullable();
            $table->text('altri_rischi')->nullable();
            $table->text('misure')->nullable();
            $table->json('campi')->nullable();
            // La stima della voce, quando non è la più alta dei suoi rischi.
            $table->unsignedTinyInteger('stima')->nullable();
            // La lavorazione del diagramma di Gantt a cui corrisponde, se c'è:
            // da lì vengono date e impresa per le interferenze.
            $table->foreignId('lavorazione_id')->nullable()->constrained('lavorazioni')->nullOnDelete();
            $table->foreignId('voce_libreria_id')->nullable()->constrained('voci_libreria')->nullOnDelete();
            $table->timestamps();

            $table->index(['piano_sicurezza_id', 'ordine']);
        });

        Schema::create('revisioni_piano', function (Blueprint $table) {
            $table->id();
            $table->foreignId('piano_sicurezza_id')->constrained('piani_sicurezza')->cascadeOnDelete();
            // Da 0: la prima emissione di un PSC è la «rev. 0».
            $table->unsignedSmallInteger('numero');
            $table->date('data');
            $table->string('motivo')->nullable();
            // Il documento composto, congelato. Vedi la nota in testa.
            $table->longText('contenuto');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['piano_sicurezza_id', 'numero']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('revisioni_piano');
        Schema::dropIfExists('voci_piano');
        Schema::dropIfExists('piani_sicurezza');
        Schema::dropIfExists('testi_studio_sicurezza');
        Schema::dropIfExists('voci_libreria');
    }
};
