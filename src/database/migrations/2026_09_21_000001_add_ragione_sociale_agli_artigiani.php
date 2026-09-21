<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Anche l'artigiano ha una ragione sociale.
 *
 * Un artigiano è un'impresa senza dipendenti, non una persona che lavora in
 * nero: ha una ditta individuale con un nome — «Rossi Mario Impianti» — che è
 * quello che compare sulle fatture, sul DURC e sul cartello di cantiere. Il
 * nome e il cognome restano quelli della persona, perché è con quelli che lo si
 * cerca e lo si chiama.
 *
 * Facoltativa: un artigiano che lavora con il proprio nome e basta non ne ha
 * una, e obbligarlo a inventarsela vorrebbe dire riempire l'anagrafica di
 * ragioni sociali uguali al nominativo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('artigiani', function (Blueprint $table) {
            $table->string('ragione_sociale')->nullable()->after('cognome');
        });
    }

    public function down(): void
    {
        Schema::table('artigiani', function (Blueprint $table) {
            $table->dropColumn('ragione_sociale');
        });
    }
};
