<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Timbro e firma passano dal singolo PSC al tecnico.
 *
 * Sul piano andavano ricaricati in ogni cantiere, anche quando il coordinatore
 * è sempre lo stesso. Ora stanno in `tecnici.timbro_path` (vedi TimbroTecnico)
 * e il PSC li prende dal CSP e dal CSE del cantiere.
 *
 * Quelli già caricati su un piano passano al tecnico che in quel cantiere è
 * CSP o CSE, se il tecnico non ne ha già uno; fra più piani vince quello
 * modificato più di recente. Il file è **copiato** nella cartella dei timbri e
 * non spostato: le revisioni già emesse citano il vecchio percorso. Nella
 * cartella del piano resta solo quello che una revisione cita, e il resto se ne
 * va con il piano.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tecnici', function (Blueprint $table) {
            $table->string('timbro_path')->nullable()->after('colore');
        });

        if (! Schema::hasColumn('piani_sicurezza', 'firme')) {
            return;
        }

        $disco = Storage::disk('public');

        $piani = DB::table('piani_sicurezza')
            ->join('cantieri', 'cantieri.id', '=', 'piani_sicurezza.cantiere_id')
            ->whereNotNull('piani_sicurezza.firme')
            ->orderByDesc('piani_sicurezza.updated_at')
            ->get(['piani_sicurezza.id', 'piani_sicurezza.firme', 'cantieri.csp_tecnico_id', 'cantieri.cse_tecnico_id']);

        foreach ($piani as $piano) {
            $firme = json_decode((string) $piano->firme, true) ?: [];

            foreach (['csp' => $piano->csp_tecnico_id, 'cse' => $piano->cse_tecnico_id] as $ruolo => $tecnico) {
                $percorso = $firme[$ruolo]['percorso'] ?? null;
                if (! $tecnico || ! $percorso || ! $disco->exists($percorso)) {
                    continue;
                }
                if (DB::table('tecnici')->where('id', $tecnico)->whereNotNull('timbro_path')->exists()) {
                    continue;
                }

                // Un nome nuovo, non quello del piano: TimbroTecnico decide se un
                // file è citato cercandone il nome nelle revisioni, e con lo
                // stesso nome la copia sembrerebbe citata da quelle che citano
                // l'originale, e non si cancellerebbe mai.
                $nuovo = 'timbri/'.Str::uuid()->toString().'.png';
                $disco->copy($percorso, $nuovo);
                DB::table('tecnici')->where('id', $tecnico)->update(['timbro_path' => $nuovo]);
            }

            // Nella cartella del piano resta quello che una revisione cita.
            foreach ($disco->files('piani-sicurezza/'.$piano->id.'/firme') as $file) {
                $citato = DB::table('revisioni_piano')
                    ->where('piano_sicurezza_id', $piano->id)
                    ->where('contenuto', 'like', '%'.basename($file).'%')
                    ->exists();
                if (! $citato) {
                    $disco->delete($file);
                }
            }
        }

        Schema::table('piani_sicurezza', function (Blueprint $table) {
            $table->dropColumn('firme');
        });
    }

    public function down(): void
    {
        Schema::table('piani_sicurezza', function (Blueprint $table) {
            $table->json('firme')->nullable()->after('testi_rischi');
        });

        Schema::table('tecnici', function (Blueprint $table) {
            $table->dropColumn('timbro_path');
        });
    }
};
