<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * L'artigiano perde il campo libero «attività / mestiere»: il mestiere si dice
 * con le mansioni, come per le imprese.
 *
 * Due modi di dire la stessa cosa — «idraulico» scritto a mano e la mansione
 * «Idraulico / termoidraulico» — volevano dire che il filtro per mansione non
 * trovava chi aveva solo il primo, e che l'impresa e l'artigiano si
 * descrivevano in due lingue diverse.
 *
 * Quello che c'è scritto non si butta:
 *
 * - se corrisponde a **una sola** mansione dell'organizzazione — uguale, o
 *   contenuta nel suo nome («idraulico» in «Idraulico / termoidraulico») —
 *   diventa quella mansione;
 * - altrimenti, nessuna o più di una, finisce in testa alle note, dove chi lo
 *   rilegge decide che mansione dargli. Indovinare fra due mansioni, o
 *   crearne una nuova a ogni variante scritta a mano, sporcherebbe l'elenco che
 *   serve proprio a filtrare.
 */
return new class extends Migration
{
    public function up(): void
    {
        $artigiani = DB::table('artigiani')
            ->whereNotNull('attivita')
            ->where('attivita', '<>', '')
            ->get(['id', 'organization_id', 'attivita', 'note']);

        foreach ($artigiani as $a) {
            $attivita = trim($a->attivita);
            $mansioni = DB::table('mansioni')->where('organization_id', $a->organization_id);

            $uguale = (clone $mansioni)->whereRaw('LOWER(nome) = ?', [mb_strtolower($attivita)])->pluck('id');
            $trovate = $uguale->isNotEmpty()
                ? $uguale
                : (clone $mansioni)->whereRaw('LOWER(nome) LIKE ?', ['%'.mb_strtolower($attivita).'%'])->pluck('id');

            if ($trovate->count() === 1) {
                DB::table('mansionabili')->insertOrIgnore([
                    'mansione_id' => $trovate->first(),
                    'mansionabile_type' => 'artigiano',
                    'mansionabile_id' => $a->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                continue;
            }

            $note = trim((string) $a->note);
            DB::table('artigiani')->where('id', $a->id)->update([
                'note' => "Attività: {$attivita}".($note === '' ? '' : "\n\n{$note}"),
            ]);
        }

        Schema::table('artigiani', function (Blueprint $table) {
            $table->dropColumn('attivita');
        });
    }

    /**
     * Torna la colonna, vuota: quello che c'era è ormai una mansione o una
     * riga delle note, e rimetterlo a posto vorrebbe dire indovinare quale
     * delle due fosse.
     */
    public function down(): void
    {
        Schema::table('artigiani', function (Blueprint $table) {
            $table->string('attivita')->nullable()->after('ragione_sociale');
        });
    }
};
