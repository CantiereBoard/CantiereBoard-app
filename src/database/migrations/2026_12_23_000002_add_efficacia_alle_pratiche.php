<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quando una pratica diventa efficace, e le interruzioni che lo spostano.
 *
 * Molti titoli non valgono dal giorno del deposito: i lavori di una SCIA
 * alternativa al permesso di costruire cominciano trenta giorni dopo. Se nel
 * frattempo l'ufficio chiede integrazioni, la pratica si ferma e il termine si
 * allunga dei giorni in cui è rimasta ferma; se l'integrazione non arriva entro
 * il termine dato, la pratica decade.
 *
 * - `giorni_efficacia`: quanti giorni dopo `data` la pratica diventa efficace.
 *   Null per le pratiche che non ne hanno (una comunicazione di fine lavori),
 *   e zero per quelle efficaci dal deposito.
 * - `interruzioni`: le richieste di integrazione, ognuna con la data della
 *   richiesta, il termine entro cui rispondere e il giorno dell'integrazione
 *   (vuoto finché il tecnico non l'ha fatta).
 *
 * Le interruzioni sono un JSON sulla pratica e non una tabella, di
 * proposito: non hanno vita propria, si scrivono e si leggono sempre insieme
 * alla pratica nello stesso modulo, e una pratica ne ha una o due. Una tabella
 * vorrebbe dire rotte, binding e controlli di appartenenza in più per righe
 * che nessuno cerca da sole; e se ne vanno con la pratica senza che
 * l'eliminazione del cantiere o lo spostamento fra studi debbano saperlo.
 *
 * La data di efficacia e lo stato (in attesa, efficace, interrotta, decaduta)
 * non si salvano: dipendono da oggi, e una colonna andrebbe rifatta ogni notte
 * per restare vera. Li calcola PraticaEdilizia::efficacia().
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pratiche_edilizie', function (Blueprint $table) {
            $table->unsignedSmallInteger('giorni_efficacia')->nullable()->after('data');
            $table->json('interruzioni')->nullable()->after('giorni_efficacia');
        });
    }

    public function down(): void
    {
        Schema::table('pratiche_edilizie', function (Blueprint $table) {
            $table->dropColumn(['giorni_efficacia', 'interruzioni']);
        });
    }
};
