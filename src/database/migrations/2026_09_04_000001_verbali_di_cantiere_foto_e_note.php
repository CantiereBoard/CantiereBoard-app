<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * I verbali diventano di due specie, portano foto, e quelli di cantiere
 * possono riprendere punti dalle note.
 *
 * ## Perché una colonna e non una seconda tabella
 *
 * Un verbale di cantiere e un verbale di sopralluogo sulla sicurezza hanno la
 * stessa forma — una data, dei presenti, un testo, dei destinatari, un PDF che
 * parte per mail — e cambiano per **a chi servono**: il primo racconta una
 * riunione o una visita, il secondo risponde al coordinatore. Due tabelle
 * identiche vorrebbero dire due controller, due PDF e due punti da aggiornare
 * ogni volta, con la certezza che uno dei due resterebbe indietro.
 *
 * `tipo` è una stringa e non un booleano `di_sicurezza`: il giorno che servisse
 * un terzo elenco — un verbale di consegna, un verbale di fine lavori — si
 * aggiunge un valore invece di una colonna. È la stessa scelta di
 * `cose_da_fare.ambito`.
 *
 * Le righe che c'erano prima restano di **sicurezza**: è da lì che questa
 * funzione nasce, ed è dove i verbali esistenti sono stati scritti.
 *
 * ## Le foto
 *
 * Una per riga e non una galleria in JSON, perché ognuna ha una didascalia, un
 * ordine e due file sul disco, e perché il testo del verbale le richiama per
 * numero — «[foto 2]». Il numero è `ordine`, che si può cambiare senza toccare
 * i file.
 *
 * `path_stampa` è la copia rimpicciolita: uno scatto da telefono pesa cinque
 * megabyte, e dodici scatti dentro un PDF spedito per mail sono sessanta
 * megabyte che nessun server di posta accetta. L'originale resta perché è
 * quello che si è visto in cantiere, e perché l'archivio del cantiere deve
 * restituire i file come sono stati caricati.
 *
 * ## I punti presi dalle note
 *
 * Non basta il collegamento alla nota: il testo, l'autore e la data si copiano
 * qui. Una nota si elimina — è fatta apposta, non si corregge, si cancella e se
 * ne scrive un'altra — e un verbale già mandato che perdesse i suoi punti
 * diventerebbe un documento che non dice più quello che diceva. È la stessa
 * ragione per cui `verbali.destinatari` conserva l'elenco di allora invece di
 * ricavarlo oggi dai contatti del cantiere.
 *
 * `nota_id` resta lo stesso, con `nullOnDelete`: finché la nota c'è, si sa da
 * quale riga della lista è venuto il punto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('verbali', function (Blueprint $table) {
            $table->string('tipo', 20)->default('sicurezza')->after('cantiere_id');

            // L'elenco di un cantiere, separato per specie e in ordine di data:
            // è la query di ogni apertura della scheda.
            $table->index(['cantiere_id', 'tipo', 'data_verbale'], 'verbali_elenco');
        });

        Schema::create('foto_verbale', function (Blueprint $table) {
            $table->id();
            $table->foreignId('verbale_id')->constrained('verbali')->cascadeOnDelete();

            // Chi l'ha caricata può essere eliminato dal sistema; la foto no, o
            // il verbale perderebbe un pezzo di quello che raccontava.
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();

            // Il numero con cui la foto compare nel PDF e con cui il testo la
            // richiama. Parte da 1 e si riordina senza toccare i file.
            $table->unsignedSmallInteger('ordine')->default(1);
            $table->string('didascalia')->nullable();

            // Come per i documenti e per le foto delle cose da fare: percorso
            // sul disco `public`, nome originale per restituire un file sensato.
            $table->string('path');
            $table->string('nome')->nullable();

            // La copia rimpicciolita che finisce nel PDF. Nulla se non si è
            // potuta fare — senza GD, o su un formato che non si sa leggere: in
            // quel caso il PDF usa l'originale, che è peggio ma funziona.
            $table->string('path_stampa')->nullable();

            $table->timestamps();

            $table->index(['verbale_id', 'ordine']);
        });

        Schema::create('punti_nota_verbale', function (Blueprint $table) {
            $table->id();
            $table->foreignId('verbale_id')->constrained('verbali')->cascadeOnDelete();

            // La nota da cui il punto è stato preso, finché esiste. Serve a dire
            // «questo viene dalla lista note» e a non riprendere due volte la
            // stessa riga.
            $table->foreignId('nota_id')->nullable()->constrained('note_cantiere')->nullOnDelete();

            $table->unsignedSmallInteger('ordine')->default(1);

            // L'istantanea: quello che la nota diceva quando è stata ripresa.
            $table->text('testo');
            $table->string('autore')->nullable();
            $table->timestamp('scritta_il')->nullable();

            $table->timestamps();

            $table->index(['verbale_id', 'ordine']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('punti_nota_verbale');
        Schema::dropIfExists('foto_verbale');

        Schema::table('verbali', function (Blueprint $table) {
            $table->dropIndex('verbali_elenco');
            $table->dropColumn('tipo');
        });
    }
};
