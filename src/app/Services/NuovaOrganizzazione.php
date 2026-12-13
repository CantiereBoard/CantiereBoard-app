<?php

namespace App\Services;

use App\Models\Organization;
use App\Support\Moduli;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Come nasce uno studio: la riga, i moduli concessi e gli elenchi di partenza.
 *
 * Lo creano due strade — il pannello Organizzazioni del superadmin e
 * l'iscrizione autonoma — e devono produrre lo stesso studio. Prima la ricetta
 * stava nel controller del pannello; tenerla qui evita che l'iscrizione ne
 * diventi una copia che un giorno si dimentica un passo.
 */
class NuovaOrganizzazione
{
    /**
     * @param  array{nome: string, slug?: ?string, piano?: ?string, attiva?: bool, quota_spazio?: ?int}  $dati
     *         `quota_spazio` assente vuol dire quella di partenza della
     *         configurazione; presente e null vuol dire senza limite.
     * @param  list<string>|null  $moduli  null: tutti quelli concedibili.
     */
    public function crea(array $dati, ?array $moduli = null): Organization
    {
        $organizzazione = Organization::create([
            'nome' => $dati['nome'],
            'slug' => ($dati['slug'] ?? null) ?: $this->slugLibero($dati['nome']),
            'piano' => $dati['piano'] ?? null,
            'attiva' => $dati['attiva'] ?? true,
            'quota_spazio' => array_key_exists('quota_spazio', $dati)
                ? $dati['quota_spazio']
                : self::quotaDiPartenza(),
        ]);

        $this->sincronizzaModuli($organizzazione, $moduli ?? array_keys(Moduli::assegnabili()));

        // Gli elenchi di partenza (tipi di documento, mansioni, etichette,
        // categorie delle note): senza, il nuovo tenant partirebbe vuoto e
        // sembrerebbe rotto. Il seeder tocca solo chi non ne ha.
        $this->seminaElenchiIniziali($organizzazione);

        return $organizzazione;
    }

    /**
     * Sostituisce i moduli concessi al tenant.
     *
     * Revoca senza cancellare la riga: la data di concessione originale è
     * un'informazione contabile, e riattivare un modulo non deve farla sparire.
     *
     * @param  list<string>  $chiavi
     */
    public function sincronizzaModuli(Organization $organizzazione, array $chiavi): void
    {
        $validi = array_values(array_filter(
            array_unique($chiavi),
            fn (string $c) => Moduli::esiste($c) && ! Moduli::isCore($c)
        ));

        $adesso = now();

        DB::table('module_organization')
            ->where('organization_id', $organizzazione->id)
            ->update(['attivo' => false, 'updated_at' => $adesso]);

        foreach ($validi as $modulo) {
            $riga = DB::table('module_organization')
                ->where('organization_id', $organizzazione->id)
                ->where('module', $modulo);

            if ($riga->exists()) {
                $riga->update(['attivo' => true, 'scade_il' => null, 'updated_at' => $adesso]);
            } else {
                DB::table('module_organization')->insert([
                    'organization_id' => $organizzazione->id,
                    'module' => $modulo,
                    'attivo' => true,
                    'created_at' => $adesso,
                    'updated_at' => $adesso,
                ]);
            }
        }
    }

    /** La quota di un'organizzazione nuova, dalla configurazione: in byte, o nessuna. */
    public static function quotaDiPartenza(): ?int
    {
        $mb = config('spazio.quota_nuove_organizzazioni_mb');

        return is_numeric($mb) && (int) $mb > 0 ? (int) $mb * 1024 * 1024 : null;
    }

    /** Slug derivato dal nome, con un suffisso se è già preso. */
    private function slugLibero(string $nome): string
    {
        $base = Str::slug($nome) ?: 'organizzazione';
        $slug = $base;
        $n = 2;

        while (Organization::where('slug', $slug)->exists()) {
            $slug = "{$base}-{$n}";
            $n++;
        }

        return $slug;
    }

    /**
     * Copia gli elenchi di partenza nel nuovo tenant, prendendoli dal seeder
     * attraverso il comando: una sola definizione degli elenchi.
     */
    private function seminaElenchiIniziali(Organization $organizzazione): void
    {
        try {
            Artisan::call('db:seed', ['--force' => true]);
        } catch (Throwable $e) {
            // Il tenant esiste comunque: i tipi si possono aggiungere a mano o
            // rilanciando il seeder. Non è un motivo per far fallire la
            // creazione.
            Log::warning("[organizzazioni] seeder non riuscito per {$organizzazione->slug}: {$e->getMessage()}");
        }
    }
}
