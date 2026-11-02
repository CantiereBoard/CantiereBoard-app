<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Il testo di un documento caricato, per poterlo cercare.
 *
 * Chi apre la pagina pubblica di un cantiere cerca spesso una parola che sta
 * *dentro* un PDF — il nome di un lavoratore nel POS, un numero di matricola,
 * una data — e non nel nome del file. Il testo si estrae una volta sola, al
 * caricamento, e si tiene qui: leggere i PDF dal disco a ogni ricerca vorrebbe
 * dire aprire decine di file per ogni lettera scritta.
 *
 * Nullo vuol dire **non ancora letto**, stringa vuota **letto e senza testo**
 * (un'immagine, una scansione, un file che non è un PDF). La differenza serve a
 * `documenti:estrai-testo`, che riprende solo i primi: i documenti di prima di
 * questa colonna, e quelli caricati mentre il server non sapeva leggerli.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->longText('testo')->nullable()->after('note');
        });
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn('testo');
        });
    }
};
