<?php

use App\Services\InquadramentoArea;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * L'immagine dell'area passa dal singolo piano al cantiere.
 *
 * PSC e fascicolo parlano della stessa area: chiederla a ciascuno dei due
 * voleva dire caricarla due volte, e poi tenerle allineate a mano. Ora sta in
 * `cantieri.inquadramento`, con la stessa forma che aveva in
 * `piani_sicurezza.dati.inquadramento` (percorso, didascalia, nome del file).
 *
 * Se i due piani ne avevano una ciascuno, vince quella del piano modificato
 * più di recente: è la più probabile da tenere. Il file viene **copiato**
 * nella cartella del cantiere e non spostato: le revisioni già emesse citano
 * il vecchio percorso e devono continuare a ritrovarlo. Quello che non cita
 * più nessuno lo toglie la prossima pulizia (vedi InquadramentoArea).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cantieri', function (Blueprint $table) {
            $table->json('inquadramento')->nullable()->after('foto_path');
        });

        $disco = Storage::disk('public');
        $scelti = [];

        $piani = DB::table('piani_sicurezza')->orderByDesc('updated_at')->orderByDesc('id')->get(['id', 'cantiere_id', 'dati']);

        foreach ($piani as $piano) {
            $dati = json_decode((string) $piano->dati, true);
            if (! is_array($dati) || ! array_key_exists('inquadramento', $dati)) {
                continue;
            }

            $immagine = $dati['inquadramento'];
            unset($dati['inquadramento']);
            DB::table('piani_sicurezza')->where('id', $piano->id)->update(['dati' => json_encode($dati ?: (object) [])]);

            if (isset($scelti[$piano->cantiere_id]) || empty($immagine['percorso'])) {
                continue;
            }

            $nuovo = InquadramentoArea::cartella((int) $piano->cantiere_id).'/'.basename($immagine['percorso']);
            if ($disco->exists($immagine['percorso']) && ! $disco->exists($nuovo)) {
                $disco->copy($immagine['percorso'], $nuovo);
            }
            if (! $disco->exists($nuovo)) {
                // Il file era già sparito: un riferimento a niente non serve.
                continue;
            }

            $scelti[$piano->cantiere_id] = true;
            DB::table('cantieri')->where('id', $piano->cantiere_id)->update([
                'inquadramento' => json_encode(['percorso' => $nuovo] + $immagine),
            ]);
        }
    }

    public function down(): void
    {
        // All'indietro ogni piano riprende l'immagine del suo cantiere: il
        // file resta nella cartella del cantiere, che il codice di prima non
        // pulisce e quindi non cancella.
        $cantieri = DB::table('cantieri')->whereNotNull('inquadramento')->pluck('inquadramento', 'id');

        foreach ($cantieri as $id => $inquadramento) {
            foreach (DB::table('piani_sicurezza')->where('cantiere_id', $id)->get(['id', 'dati']) as $piano) {
                $dati = json_decode((string) $piano->dati, true) ?: [];
                $dati['inquadramento'] = json_decode((string) $inquadramento, true);
                DB::table('piani_sicurezza')->where('id', $piano->id)->update(['dati' => json_encode($dati)]);
            }
        }

        Schema::table('cantieri', function (Blueprint $table) {
            $table->dropColumn('inquadramento');
        });
    }
};
