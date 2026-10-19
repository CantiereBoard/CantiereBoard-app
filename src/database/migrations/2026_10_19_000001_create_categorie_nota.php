<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Le categorie delle note di cantiere: appunto, rilievo, e quelle che lo studio
 * aggiungerà.
 *
 * ## Perché obbligatoria
 *
 * Un taccuino che mescola «il committente vuole spostare il ponteggio» con le
 * misure della facciata si rilegge riga per riga per trovare l'una o l'altra.
 * Divise per categoria le note si leggono per pila: i rilievi tutti insieme
 * quando si disegna, gli appunti quando si telefona. Funziona solo se ogni nota
 * ne ha una — una pila «senza categoria» diventerebbe presto la più alta.
 *
 * ## Perché le decide l'amministratore
 *
 * Come le etichette delle cose da fare: un elenco che ognuno allunga per conto
 * proprio si riempie di «rilievo», «Rilievi» e «misure», e smette di dividere.
 *
 * ## Le note che ci sono già
 *
 * Diventano appunti: è quello che erano, scritte quando la scelta non c'era.
 * Ogni studio riceve le due categorie di partenza qui e non solo dal seeder,
 * perché senza di loro le note esistenti non avrebbero dove stare.
 */
return new class extends Migration
{
    /** Le categorie di partenza: nome, icona, colore, ordine. */
    private const PARTENZA = [
        ['Appunto', '📝', '#4a7788', 1],
        ['Rilievo', '📏', '#2f6f4f', 2],
    ];

    public function up(): void
    {
        Schema::create('categorie_nota', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('nome', 40);
            // Un'emoji, come per le etichette delle cose da fare.
            $table->string('icona', 16)->nullable();
            $table->string('colore', 7)->default('#4a7788');
            // L'ordine in cui le pile compaiono nella scheda: non è alfabetico,
            // perché «Appunto» prima di «Rilievo» è un caso — lo studio mette
            // in cima quella che usa di più.
            $table->unsignedSmallInteger('ordine')->default(0);
            $table->timestamps();

            $table->unique(['organization_id', 'nome']);
        });

        Schema::table('note_cantiere', function (Blueprint $table) {
            // Nullable nel database, obbligatoria nel controller: una categoria
            // in uso non si elimina (vedi CategoriaNotaController), ma se se ne
            // va con il suo studio la nota non deve impedirlo.
            $table->foreignId('categoria_nota_id')->nullable()->after('user_id')
                ->constrained('categorie_nota')->nullOnDelete();
        });

        $adesso = now();

        foreach (DB::table('organizations')->pluck('id') as $organizzazione) {
            foreach (self::PARTENZA as [$nome, $icona, $colore, $ordine]) {
                DB::table('categorie_nota')->insertOrIgnore([
                    'organization_id' => $organizzazione,
                    'nome' => $nome,
                    'icona' => $icona,
                    'colore' => $colore,
                    'ordine' => $ordine,
                    'created_at' => $adesso,
                    'updated_at' => $adesso,
                ]);
            }

            $appunto = DB::table('categorie_nota')
                ->where('organization_id', $organizzazione)
                ->where('nome', 'Appunto')
                ->value('id');

            DB::table('note_cantiere')
                ->whereNull('categoria_nota_id')
                ->whereIn('cantiere_id', DB::table('cantieri')->where('organization_id', $organizzazione)->select('id'))
                ->update(['categoria_nota_id' => $appunto]);
        }
    }

    public function down(): void
    {
        Schema::table('note_cantiere', function (Blueprint $table) {
            $table->dropConstrainedForeignId('categoria_nota_id');
        });

        Schema::dropIfExists('categorie_nota');
    }
};
