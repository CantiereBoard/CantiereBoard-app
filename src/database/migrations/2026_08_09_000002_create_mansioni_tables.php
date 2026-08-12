<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mansioni: che mestiere fa un'impresa o un artigiano.
 *
 * Idraulico, elettricista, edile, infissi… Sono etichette dell'organizzazione,
 * non un elenco fisso calato dall'alto: ogni studio lavora con le categorie che
 * gli servono, e le stesse parole cambiano significato da un cantiere all'altro.
 *
 * La relazione è **polimorfa** perché la stessa mansione deve poter descrivere
 * sia un'impresa sia un artigiano, che qui sono due tabelle distinte. Gli alias
 * 'impresa' e 'artigiano' sono già registrati in AppServiceProvider ed è lo
 * stesso meccanismo con cui si agganciano i documenti.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mansioni', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('nome');
            $table->timestamps();

            // Unica dentro l'organizzazione: due "Idraulico" nello stesso
            // elenco renderebbero il filtro ambiguo.
            $table->unique(['organization_id', 'nome']);
        });

        Schema::create('mansionabili', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mansione_id')->constrained('mansioni')->cascadeOnDelete();
            $table->morphs('mansionabile');
            $table->timestamps();

            $table->unique(['mansione_id', 'mansionabile_id', 'mansionabile_type'], 'mansionabili_unico');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mansionabili');
        Schema::dropIfExists('mansioni');
    }
};
