<?php

namespace App\Services;

use App\Enums\Ruolo;
use App\Models\Artigiano;
use App\Models\Cantiere;
use App\Models\Document;
use App\Models\Impresa;
use App\Models\Organization;
use App\Models\Tecnico;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Elimina un'organizzazione intera: cantieri, anagrafiche, persone e **i loro
 * file sul disco**.
 *
 * Esiste per separare un'installazione in due (vedi docs/bunt.md): si copia
 * tutto, e poi da una parte si eliminano gli studi che se ne vanno, dall'altra
 * quelli che restano. Serve lo stesso comando dalle due parti.
 *
 * ## Perché non basta cancellare la riga di `organizations`
 *
 * Le righe del database se ne andrebbero quasi tutte da sole, in cascata. Due
 * cose no:
 *
 * - **i file.** Stanno in cartelle per specie (`disegni/`, `fotografie/`, …),
 *   non per studio: senza passare da qui resterebbero tutti, e nessuno saprebbe
 *   più di chi sono;
 * - **le righe polimorfe**, che non hanno una foreign key che le porti via:
 *   documenti di imprese e artigiani, mansioni assegnate, indirizzi email e
 *   referenti, allegati, token di accesso.
 *
 * Per questo l'ordine è: i cantieri uno per uno con EliminazioneCantiere (che
 * sa già quali file lascia un cantiere, ed è il posto dove si aggiungono),
 * poi quello che sta fuori dai cantieri — anagrafiche, persone, studio — e
 * solo alla fine la riga dello studio.
 *
 * ## Niente transazione unica, ed è voluto
 *
 * I file cancellati non tornano indietro con un rollback: una transazione
 * sola darebbe l'impressione di un'operazione annullabile che non lo è.
 * Ogni cantiere invece si elimina per intero o per niente, e lo studio resta
 * in piedi finché non è vuoto. Se qualcosa si interrompe a metà, si rilancia
 * il comando e riparte da quello che è rimasto.
 *
 * ## Quando si aggiunge una funzione
 *
 * Un file legato a un cantiere va in EliminazioneCantiere, e qui arriva da
 * solo. Un file legato a qualcos'altro dello studio (un'anagrafica, una
 * persona, lo studio stesso), o una tabella polimorfa che punta a una di
 * queste, va aggiunto qui. La prova `EliminazioneOrganizzazioneTest` se ne
 * accorge: controlla che dopo l'eliminazione disco e tabelle tornino
 * esattamente com'erano prima che lo studio esistesse.
 */
class EliminazioneOrganizzazione
{
    public function __construct(private EliminazioneCantiere $cantieri) {}

    /**
     * Cosa succederebbe, senza scrivere niente.
     *
     * @return array<string, mixed>
     */
    public function pianifica(Organization $studio): array
    {
        $utenti = User::query()->where('organization_id', $studio->id)->orderBy('name')->get();
        $cantieri = Cantiere::withoutGlobalScopes()->where('organization_id', $studio->id)->orderBy('nome')->get(['id', 'nome']);
        $idUtenti = $utenti->pluck('id');

        return [
            'studio' => ['id' => $studio->id, 'nome' => $studio->nome, 'slug' => $studio->slug, 'attiva' => (bool) $studio->attiva],
            'superadmin' => $utenti->filter(fn (User $u) => $u->ruoloReale() === Ruolo::Superadmin)->pluck('email')->values()->all(),
            'utenti' => $utenti->map(fn (User $u) => "{$u->name} <{$u->email}> · {$u->ruoloReale()->value}")->all(),
            'cantieri' => $cantieri->pluck('nome')->all(),
            'imprese' => Impresa::withoutGlobalScopes()->where('organization_id', $studio->id)->count(),
            'artigiani' => Artigiano::withoutGlobalScopes()->where('organization_id', $studio->id)->count(),
            'tecnici' => Tecnico::withoutGlobalScopes()->where('organization_id', $studio->id)->count(),
            'documenti_anagrafiche' => $this->documentiDelleAnagrafiche($studio)->count(),

            // Gli ospiti che attraversano il confine. Con uno studio che non
            // condivide niente sono liste vuote; se non lo sono, qualcuno perde
            // l'accesso a un cantiere e va saputo prima.
            'ospiti_persi' => DB::table('cantiere_user')
                ->join('users', 'users.id', '=', 'cantiere_user.user_id')
                ->join('cantieri', 'cantieri.id', '=', 'cantiere_user.cantiere_id')
                ->whereIn('cantiere_user.cantiere_id', $cantieri->pluck('id'))
                ->where('users.organization_id', '!=', $studio->id)
                ->orderBy('users.email')
                ->get(['users.email', 'cantieri.nome'])
                ->map(fn ($r) => "{$r->email} — {$r->nome}")
                ->all(),
            'ospitalita_perse' => DB::table('cantiere_user')
                ->join('users', 'users.id', '=', 'cantiere_user.user_id')
                ->join('cantieri', 'cantieri.id', '=', 'cantiere_user.cantiere_id')
                ->whereIn('cantiere_user.user_id', $idUtenti)
                ->where('cantieri.organization_id', '!=', $studio->id)
                ->orderBy('users.email')
                ->get(['users.email', 'cantieri.nome'])
                ->map(fn ($r) => "{$r->email} — {$r->nome}")
                ->all(),
        ];
    }

    /**
     * Elimina lo studio. Rifiuta quello che contiene un superadmin: è chi
     * amministra l'installazione, e senza di lui non resta nessuno che possa
     * entrare a sistemare.
     *
     * @return array<string, mixed> il piano, come pianifica()
     */
    public function esegui(Organization $studio): array
    {
        $piano = $this->pianifica($studio);

        if ($piano['superadmin'] !== []) {
            throw new RuntimeException(
                'In questo studio c\'è un superadmin ('.implode(', ', $piano['superadmin']).'): '
                .'spostalo prima in uno studio che resta (utente:sposta), o crea un superadmin altrove con admin:crea.'
            );
        }

        // 1. I cantieri, ognuno con i suoi file.
        Cantiere::withoutGlobalScopes()
            ->where('organization_id', $studio->id)
            ->orderBy('id')
            ->get()
            ->each(fn (Cantiere $cantiere) => DB::transaction(fn () => $this->cantieri->elimina($cantiere)));

        DB::transaction(function () use ($studio): void {
            // 2. Le anagrafiche: i loro documenti (visure, DURC) e i timbri dei
            //    tecnici sono file; mansioni, indirizzi email e referenti sono
            //    righe polimorfe, senza una foreign key che le porti via.
            foreach ($this->documentiDelleAnagrafiche($studio)->get() as $documento) {
                $this->cancella($documento->file_path);
                $documento->delete();
            }

            $timbri = Tecnico::withoutGlobalScopes()->where('organization_id', $studio->id)->whereNotNull('timbro_path')->pluck('timbro_path');
            Storage::disk('public')->delete($timbri->all());

            foreach ($this->anagrafiche($studio) as $tipo => $id) {
                DB::table('mansionabili')->where('mansionabile_type', $tipo)->whereIn('mansionabile_id', $id)->delete();
                DB::table('indirizzi_email')->where('contattabile_type', $tipo)->whereIn('contattabile_id', $id)->delete();
                DB::table('referenti')->where('contattabile_type', $tipo)->whereIn('contattabile_id', $id)->delete();
            }

            // 3. Le segnalazioni: la schermata allegata.
            $schermate = DB::table('segnalazioni')->where('organization_id', $studio->id)->whereNotNull('immagine_path')->pluck('immagine_path');
            Storage::disk('public')->delete($schermate->all());

            // 4. Le persone, passando dal modello: il `deleting` di User toglie
            //    attestati dei corsi e logo personale. I token di accesso sono
            //    polimorfi e restano se non li si toglie.
            foreach (User::query()->where('organization_id', $studio->id)->get() as $utente) {
                $utente->tokens()->delete();
                $utente->delete();
            }

            // 5. Lo studio: il logo e la sua cartella, poi la riga, che porta
            //    via in cascata anagrafiche, tipi di documento, mansioni e il
            //    resto della configurazione.
            $studio->eliminaLogo();
            Storage::disk('public')->deleteDirectory("organizzazioni/{$studio->id}");
            $studio->delete();
        });

        return $piano;
    }

    /** I documenti propri di imprese, artigiani e tecnici dello studio. */
    private function documentiDelleAnagrafiche(Organization $studio)
    {
        return Document::withoutGlobalScopes()->where(function ($q) use ($studio) {
            foreach ($this->anagrafiche($studio) as $tipo => $id) {
                $q->orWhere(fn ($q) => $q->where('documentable_type', $tipo)->whereIn('documentable_id', $id));
            }
        });
    }

    /**
     * Gli id delle anagrafiche dello studio, per tipo polimorfo.
     *
     * @return array<string, \Illuminate\Database\Query\Builder>
     */
    private function anagrafiche(Organization $studio): array
    {
        $risultato = [];

        foreach ([Impresa::class, Artigiano::class, Tecnico::class] as $classe) {
            $modello = new $classe;
            $risultato[$modello->getMorphClass()] = DB::table($modello->getTable())->select('id')->where('organization_id', $studio->id);
        }

        return $risultato;
    }

    private function cancella(?string $percorso): void
    {
        if ($percorso) {
            Storage::disk('public')->delete($percorso);
        }
    }
}
