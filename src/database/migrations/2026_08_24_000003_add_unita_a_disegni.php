<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * L'unità di misura del disegno.
 *
 * Un DXF non contiene distanze in metri o in millimetri: contiene numeri, e
 * dice a parte in che unità vanno letti (`$INSUNITS` nell'intestazione). Senza
 * quel dato lo strumento di misura potrebbe solo dire «4500», lasciando a chi
 * guarda il compito di indovinare se sono millimetri, centimetri o piedi.
 *
 * Si legge una volta sola, durante la normalizzazione del file, e si conserva
 * qui: il visualizzatore non ha in mano il DXF grezzo — lo legge un lavoratore
 * a parte e ne tiene solo la geometria — e rileggerlo dal browser per un numero
 * vorrebbe dire scaricare il disegno due volte.
 *
 * Nullable perché il campo è facoltativo e parecchi disegni non lo compilano:
 * in quel caso le misure si mostrano in unità di disegno, dicendolo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('disegni', function (Blueprint $table) {
            // La sigla già pronta da mostrare ('mm', 'cm', 'm', 'in', 'ft'…) e
            // non il codice numerico del DXF: la traduzione la fa una volta chi
            // legge il file, non ogni pezzo di interfaccia che deve scriverla.
            $table->string('unita', 8)->nullable()->after('layers');
        });
    }

    public function down(): void
    {
        Schema::table('disegni', function (Blueprint $table) {
            $table->dropColumn('unita');
        });
    }
};
