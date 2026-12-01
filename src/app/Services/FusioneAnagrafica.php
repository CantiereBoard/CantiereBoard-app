<?php

namespace App\Services;

use App\Models\Artigiano;
use App\Models\Document;
use App\Models\Impresa;
use App\Models\Tecnico;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Due maestranze che devono diventarne una, o una che se ne va lasciando il suo
 * posto a un'altra.
 *
 * ## I due gesti, e perché sono due
 *
 * **Unisci** — sono la stessa ditta scritta due volte: «Edilrossi srl» e «Edil
 * Rossi S.r.l.». Una lista con dentro tutte e due è peggio di una lista
 * incompleta, perché i documenti finiscono su una e le lavorazioni sull'altra, e
 * nessuna delle due racconta la verità. Qui si tiene **tutto**: i dati li
 * sceglie chi unisce campo per campo, contatti e mansioni si sommano, i
 * documenti passano tutti — sono della stessa ditta.
 *
 * **Sostituisci ed elimina** — sono due ditte diverse, e quella che se ne va
 * aveva il posto sbagliato: il lavoro lo faceva l'altra. I riferimenti passano,
 * ma i dati no, e i documenti si decidono **per tipo**: un DURC è dell'impresa
 * che l'ha ottenuto, e intestarlo a un'altra sarebbe un falso; un'attestazione
 * generica magari si tiene.
 *
 * In tutti e due i casi **i riferimenti si spostano**, e quelli ai verbali si
 * spostano sempre: un verbale dice chi era presente quel giorno, e l'unico modo
 * di non riscrivere quel giorno quando una delle due schede sparisce è farlo
 * puntare all'altra. Per questo una maestranza che è stata a un verbale non si
 * elimina senza dire chi prende il suo posto — vedi `sostituisciEdElimina`.
 *
 * ## Dove una maestranza è agganciata
 *
 * È l'elenco che nessuno ha in mente tutto insieme, ed è il motivo per cui
 * questo servizio esiste invece di sei `update` sparsi nei controller: le
 * associazioni ai cantieri, le lavorazioni assegnate, i preventivi, le presenze
 * ai verbali, i contatti utili dei cantieri, le mansioni, i documenti e — per i
 * tecnici — le tre figure del cantiere.
 *
 * I pivot hanno una chiave unica sulla coppia: se le due maestranze stanno sullo
 * stesso cantiere, spostare la riga a mano darebbe un duplicato — ed è il caso
 * **normale** proprio quando si scopre che erano la stessa. Per questo ogni
 * spostamento cancella prima le righe che la superstite ha già.
 *
 * ## Cosa non si sposta
 *
 * Il pivot con gli utenti. Non dice più chi può vedere la scheda (le anagrafiche
 * sono di tutta l'organizzazione, vedi `VisibileATuttaLOrganizzazione`): dice chi
 * l'ha creata, e la scheda che resta è stata creata da chi l'ha creata. Portarsi
 * dietro anche l'altro proprietario cambierebbe il nome scritto nell'elenco
 * accanto a una riga che non è cambiata.
 */
class FusioneAnagrafica
{
    /**
     * Come è fatta ogni specie: la classe, la colonna che la nomina nei pivot e
     * i pivot stessi, ognuno con l'altra metà della sua chiave unica.
     */
    private const SPECIE = [
        'impresa' => [
            'classe' => Impresa::class,
            'colonna' => 'impresa_id',
            'pivot' => [
                ['tabella' => 'cantiere_impresa', 'con' => 'cantiere_id'],
                ['tabella' => 'verbale_impresa', 'con' => 'verbale_id'],
                ['tabella' => 'mansionabili', 'con' => 'mansione_id', 'morph' => 'mansionabile'],
            ],
        ],
        'artigiano' => [
            'classe' => Artigiano::class,
            'colonna' => 'artigiano_id',
            'pivot' => [
                ['tabella' => 'cantiere_artigiano', 'con' => 'cantiere_id'],
                ['tabella' => 'verbale_artigiano', 'con' => 'verbale_id'],
                ['tabella' => 'mansionabili', 'con' => 'mansione_id', 'morph' => 'mansionabile'],
            ],
        ],
        'tecnico' => [
            'classe' => Tecnico::class,
            'colonna' => 'tecnico_id',
            'pivot' => [
                ['tabella' => 'cantiere_tecnico', 'con' => 'cantiere_id'],
            ],
        ],
    ];

    /**
     * Le colonne polimorfe che nominano una maestranza dentro le righe di
     * qualcun altro. Valgono per tutte le specie: gli alias sono gli stessi.
     */
    private const POLIMORFE = [
        ['tabella' => 'lavorazioni', 'tipo' => 'assegnatario_type', 'id' => 'assegnatario_id'],
        ['tabella' => 'preventivi', 'tipo' => 'fornitore_type', 'id' => 'fornitore_id'],
        ['tabella' => 'contatti_cantiere', 'tipo' => 'anagrafica_type', 'id' => 'anagrafica_id'],
    ];

    /** Le tre figure del cantiere: puntano a un tecnico e a nient'altro. */
    private const FIGURE = ['direttore_lavori_tecnico_id', 'csp_tecnico_id', 'cse_tecnico_id', 'rup_tecnico_id'];

    /** La chiave con cui si raggruppano i documenti senza tipo. */
    public const DOCUMENTI_LIBERI = 'liberi';

    /** @return list<string> */
    public static function specie(): array
    {
        return array_keys(self::SPECIE);
    }

    public static function classe(string $tipo): string
    {
        return self::SPECIE[$tipo]['classe'] ?? throw new RuntimeException("Specie sconosciuta: {$tipo}.");
    }

    /**
     * Dove compare una maestranza, nei termini in cui lo si chiede a chi deve
     * decidere: non «sette righe in quattro tabelle» ma «tre cantieri, cinque
     * lavorazioni, due verbali».
     *
     * @return array<string, mixed>
     */
    public function utilizzo(string $tipo, Model $anagrafica): array
    {
        $conf = self::SPECIE[$tipo];
        $id = $anagrafica->getKey();

        return [
            'cantieri' => $this->cantieriCoinvolti($tipo, $conf, $id),
            'lavorazioni' => DB::table('lavorazioni')
                ->where('assegnatario_type', $tipo)->where('assegnatario_id', $id)->count(),
            'preventivi' => DB::table('preventivi')
                ->where('fornitore_type', $tipo)->where('fornitore_id', $id)->count(),
            'verbali' => $this->presenzeAiVerbali($tipo, $id),
            'contatti' => DB::table('contatti_cantiere')
                ->where('anagrafica_type', $tipo)->where('anagrafica_id', $id)->count(),
            'figure' => $tipo !== 'tecnico' ? 0 : collect(self::FIGURE)
                ->sum(fn (string $colonna) => DB::table('cantieri')->where($colonna, $id)->count()),
            // Raggruppati per tipo, perché è per tipo che si decide se passano o
            // se se ne vanno: un DURC e un allegato libero non si trattano allo
            // stesso modo.
            'documenti' => $this->documentiPerTipo($tipo, $id),
        ];
    }

    /** Se togliere questa maestranza senza una sostituta cancellerebbe qualcosa. */
    public function serveUnaSostituta(string $tipo, Model $anagrafica): bool
    {
        return $this->agganciata($this->utilizzo($tipo, $anagrafica));
    }

    /**
     * La stessa domanda a chi ha già l'utilizzo in mano.
     *
     * Esiste perché `utilizzo()` è una dozzina di conteggi, e chi l'ha appena
     * chiesto non deve rifarli solo per sapere se la scheda è agganciata.
     *
     * I documenti non contano: non tengono in piedi niente di qualcun altro, e
     * si decide cosa farne. Contano i posti in cui la scheda **occupa un
     * ruolo** — un cantiere, una lavorazione, un preventivo, un verbale, un
     * contatto utile, una figura — perché quelli non sono suoi.
     *
     * @param  array<string, mixed>  $utilizzo
     */
    public function agganciata(array $utilizzo): bool
    {
        return $utilizzo['cantieri'] !== []
            || $utilizzo['lavorazioni'] > 0
            || $utilizzo['preventivi'] > 0
            || $utilizzo['verbali'] > 0
            || $utilizzo['contatti'] > 0
            || $utilizzo['figure'] > 0;
    }

    /**
     * Unisce `$assorbita` in `$superstite`: stessa ditta, una scheda sola.
     *
     * I campi arrivano già scelti da chi unisce — `$campi` è il risultato del
     * modulo, non una regola automatica: fra due partite IVA diverse il
     * programma non può sapere quale sia quella buona, e indovinare vorrebbe
     * dire scriverne una sbagliata senza dirlo a nessuno.
     *
     * @param  array<string, mixed>  $campi  i valori da tenere sulla superstite
     */
    public function unisci(string $tipo, Model $assorbita, Model $superstite, array $campi): Model
    {
        if ($assorbita->is($superstite)) {
            throw new RuntimeException('Una maestranza non si unisce a se stessa.');
        }

        return DB::transaction(function () use ($tipo, $assorbita, $superstite, $campi) {
            $superstite->fill($campi);
            // Il timbro della scheda che se ne va passa alla superstite, se lei
            // non ne ha uno: è la stessa persona, e i suoi PSC lo stampavano.
            if ($tipo === 'tecnico' && ! $superstite->timbro_path && $assorbita->timbro_path) {
                $superstite->timbro_path = $assorbita->timbro_path;
            }
            $superstite->save();

            $this->spostaRiferimenti($tipo, $assorbita, $superstite);
            $this->spostaContatti($assorbita, $superstite);
            $this->spostaDocumenti($tipo, $assorbita, $superstite, tutti: true);

            $this->eliminaResto($assorbita);

            return $superstite->refresh();
        });
    }

    /**
     * Toglie `$assorbita` lasciando il suo posto a `$superstite`, che è
     * un'**altra** maestranza: passano i riferimenti, non i dati.
     *
     * Senza sostituta si elimina solo una maestranza che non è agganciata a
     * niente: altrimenti sparirebbe anche il suo passaggio da un cantiere o la
     * sua presenza a un verbale, che non sono suoi — sono di quel cantiere e di
     * quel verbale.
     *
     * @param  array<string, string>  $documenti  chiave del tipo => 'sposta'|'elimina'
     */
    public function sostituisciEdElimina(string $tipo, Model $assorbita, ?Model $superstite, array $documenti): void
    {
        if ($superstite?->is($assorbita)) {
            throw new RuntimeException('Una maestranza non si sostituisce con se stessa.');
        }

        if ($superstite === null && $this->serveUnaSostituta($tipo, $assorbita)) {
            throw new RuntimeException('Questa maestranza è usata: serve dire chi prende il suo posto.');
        }

        DB::transaction(function () use ($tipo, $assorbita, $superstite, $documenti) {
            if ($superstite !== null) {
                $this->spostaRiferimenti($tipo, $assorbita, $superstite);
                $this->spostaDocumenti($tipo, $assorbita, $superstite, tutti: false, scelte: $documenti);
            }

            $this->eliminaResto($assorbita);
        });
    }

    // --- I pezzi ------------------------------------------------------------

    /**
     * Tutto quello che la nomina: lavorazioni, preventivi, contatti utili,
     * pivot, e per i tecnici le tre figure del cantiere.
     *
     * I documenti no: li tratta `spostaDocumenti`, che sa anche quali lasciare
     * indietro.
     */
    private function spostaRiferimenti(string $tipo, Model $assorbita, Model $superstite): void
    {
        foreach (self::POLIMORFE as $r) {
            DB::table($r['tabella'])
                ->where($r['tipo'], $tipo)
                ->where($r['id'], $assorbita->getKey())
                ->update([$r['id'] => $superstite->getKey()]);
        }

        if ($tipo === 'tecnico') {
            foreach (self::FIGURE as $colonna) {
                DB::table('cantieri')
                    ->where($colonna, $assorbita->getKey())
                    ->update([$colonna => $superstite->getKey()]);
            }
        }

        $this->spostaPivot($tipo, $assorbita->getKey(), $superstite->getKey());
    }

    /**
     * I pivot, buttando via quello che la superstite ha già.
     *
     * Non è un dettaglio: cantiere e verbale hanno la coppia come chiave unica,
     * e due maestranze sullo stesso cantiere sono il caso normale quando si
     * scopre che erano la stessa. La riga che si tiene è quella della superstite
     * — con il suo ruolo in cantiere, che è quello già scritto nella scheda che
     * sopravvive.
     */
    private function spostaPivot(string $tipo, int $daId, int $aId): void
    {
        foreach (self::SPECIE[$tipo]['pivot'] as $pivot) {
            $morph = $pivot['morph'] ?? null;
            $colonna = $morph !== null ? "{$morph}_id" : self::SPECIE[$tipo]['colonna'];

            $righe = fn (int $id) => DB::table($pivot['tabella'])
                ->where($colonna, $id)
                ->when($morph !== null, fn ($q) => $q->where("{$morph}_type", $tipo));

            $giaPresenti = $righe($aId)->pluck($pivot['con'])->all();

            if ($giaPresenti !== []) {
                $righe($daId)->whereIn($pivot['con'], $giaPresenti)->delete();
            }

            $righe($daId)->update([$colonna => $aId]);
        }
    }

    /**
     * Email e referenti: passano quelli che la superstite non ha già.
     *
     * Si scrive con `forceFill` e non con `update`: su `IndirizzoEmail` e
     * `Referente` le due colonne polimorfe stanno **fuori** dal `fillable` — chi
     * le ha scritte non voleva che un modulo potesse spostare un recapito da
     * un'anagrafica all'altra — e un `update` le scarterebbe in silenzio,
     * lasciando il recapito attaccato alla scheda che sta per sparire. Qui lo
     * spostamento è proprio l'intenzione, e si dichiara.
     */
    private function spostaContatti(Model $assorbita, Model $superstite): void
    {
        $destinazione = [
            'contattabile_type' => $superstite->getMorphClass(),
            'contattabile_id' => $superstite->getKey(),
        ];

        $email = $superstite->indirizziEmail->pluck('email')
            ->map(fn ($e) => mb_strtolower(trim((string) $e)))->all();

        foreach ($assorbita->indirizziEmail as $indirizzo) {
            if (in_array(mb_strtolower(trim((string) $indirizzo->email)), $email, true)) {
                continue;
            }

            $indirizzo->forceFill($destinazione)->save();
        }

        // Un referente si riconosce dal telefono prima che dal nome: lo stesso
        // numero sotto due nomi è la stessa persona — «Mario Rossi» e «M.
        // Rossi» — e due righe uguali in una rubrica sono rumore. Chi non ha
        // numero passa: non c'è modo di dire se è un doppione, e perderlo
        // sarebbe peggio.
        $numeri = $superstite->referenti->pluck('telefono')
            ->map(fn ($t) => $this->numero($t))
            ->filter()->all();

        foreach ($assorbita->referenti as $referente) {
            $numero = $this->numero($referente->telefono);

            if ($numero !== '' && in_array($numero, $numeri, true)) {
                continue;
            }

            $referente->forceFill($destinazione)->save();
        }
    }

    /**
     * Un numero di telefono ridotto a quello che lo identifica.
     *
     * Il prefisso internazionale è la differenza più comune fra due copie dello
     * stesso numero: una persona lo scrive «333 1234567», un'altra «+39
     * 3331234567», e confrontando le cifre così come sono resterebbero due
     * referenti identici nella stessa rubrica. Si toglie quindi il prefisso
     * italiano quando sotto resta un numero intero — nove cifre è il minimo per
     * un numero italiano — e non si toccano i numeri esteri, dove il prefisso è
     * parte del numero.
     */
    private function numero(?string $telefono): string
    {
        $cifre = preg_replace('/\D/', '', (string) $telefono) ?? '';

        foreach (['0039', '39'] as $prefisso) {
            if (str_starts_with($cifre, $prefisso) && strlen($cifre) - strlen($prefisso) >= 9) {
                return substr($cifre, strlen($prefisso));
            }
        }

        return $cifre;
    }

    /**
     * I documenti: tutti, o quelli che chi decide ha detto di tenere.
     *
     * Un tipo non nominato nelle scelte **passa**. Il silenzio deve cadere dalla
     * parte che si può correggere dopo: un documento spostato per sbaglio si
     * sposta indietro, un file cancellato no. Chi vuole che se ne vada lo dice.
     *
     * @param  array<string, string>  $scelte  chiave del tipo => 'sposta'|'elimina'
     */
    private function spostaDocumenti(string $tipo, Model $assorbita, Model $superstite, bool $tutti, array $scelte = []): void
    {
        $documenti = Document::query()
            ->where('documentable_type', $tipo)
            ->where('documentable_id', $assorbita->getKey())
            ->get();

        foreach ($documenti as $documento) {
            $chiave = (string) ($documento->document_type_id ?? self::DOCUMENTI_LIBERI);

            if (! $tutti && ($scelte[$chiave] ?? 'sposta') === 'elimina') {
                continue;
            }

            $documento->update([
                'documentable_type' => $superstite->getMorphClass(),
                'documentable_id' => $superstite->getKey(),
            ]);
        }
    }

    /**
     * Quello che resta attaccato alla scheda che se ne va: i documenti non
     * passati — **con i loro file**, o resterebbero a occupare il disco senza
     * più niente che li nomini — e poi la riga stessa.
     *
     * Email e referenti se ne vanno con lei: li cancella l'aggancio su
     * `HaContatti`, che sa che sono righe polimorfe senza foreign key.
     */
    private function eliminaResto(Model $assorbita): void
    {
        $rimasti = Document::query()
            ->where('documentable_type', $assorbita->getMorphClass())
            ->where('documentable_id', $assorbita->getKey())
            ->get();

        foreach ($rimasti as $documento) {
            if ($documento->file_path) {
                Storage::disk('public')->delete($documento->file_path);
            }

            $documento->delete();
        }

        $assorbita->delete();

        // Il timbro di un tecnico, se nessun altro e nessuna revisione lo cita.
        if ($assorbita instanceof Tecnico) {
            app(TimbroTecnico::class)->pulisci([$assorbita->timbro_path]);
        }
    }

    /** @return list<array{cantiere_id: int, nome: string}> */
    private function cantieriCoinvolti(string $tipo, array $conf, int $id): array
    {
        $ids = collect();

        if ($pivotCantiere = collect($conf['pivot'])->firstWhere('con', 'cantiere_id')) {
            $ids = $ids->merge(DB::table($pivotCantiere['tabella'])
                ->where($conf['colonna'], $id)->pluck('cantiere_id'));
        }

        $ids = $ids
            // Una lavorazione sta su un gantt, e il gantt su un cantiere.
            ->merge(DB::table('lavorazioni')
                ->join('gantt', 'gantt.id', '=', 'lavorazioni.gantt_id')
                ->where('lavorazioni.assegnatario_type', $tipo)
                ->where('lavorazioni.assegnatario_id', $id)
                ->pluck('gantt.cantiere_id'))
            ->merge(DB::table('preventivi')
                ->where('fornitore_type', $tipo)->where('fornitore_id', $id)->pluck('cantiere_id'))
            ->merge(DB::table('contatti_cantiere')
                ->where('anagrafica_type', $tipo)->where('anagrafica_id', $id)->pluck('cantiere_id'));

        if ($tipo === 'tecnico') {
            foreach (self::FIGURE as $colonna) {
                $ids = $ids->merge(DB::table('cantieri')->where($colonna, $id)->pluck('id'));
            }
        } else {
            $ids = $ids->merge(DB::table("verbale_{$tipo}")
                ->join('verbali', 'verbali.id', '=', "verbale_{$tipo}.verbale_id")
                ->where("verbale_{$tipo}.{$conf['colonna']}", $id)
                ->pluck('verbali.cantiere_id'));
        }

        $ids = $ids->filter()->map(fn ($x) => (int) $x)->unique()->values()->all();

        if ($ids === []) {
            return [];
        }

        return DB::table('cantieri')->whereIn('id', $ids)
            ->orderBy('nome')
            ->get(['id', 'nome'])
            ->map(fn ($r) => ['cantiere_id' => (int) $r->id, 'nome' => $r->nome])
            ->all();
    }

    private function presenzeAiVerbali(string $tipo, int $id): int
    {
        if ($tipo === 'tecnico') {
            return 0;
        }

        return DB::table("verbale_{$tipo}")
            ->where(self::SPECIE[$tipo]['colonna'], $id)
            ->count();
    }

    /** @return list<array{chiave: string, nome: string, quanti: int}> */
    private function documentiPerTipo(string $tipo, int $id): array
    {
        return Document::query()
            ->where('documentable_type', $tipo)
            ->where('documentable_id', $id)
            ->with('documentType:id,nome')
            ->get()
            ->groupBy(fn (Document $d) => (string) ($d->document_type_id ?? self::DOCUMENTI_LIBERI))
            ->map(fn ($gruppo, $chiave) => [
                'chiave' => (string) $chiave,
                'nome' => $gruppo->first()->documentType?->nome ?? 'Allegati liberi',
                'quanti' => $gruppo->count(),
            ])
            ->values()
            ->all();
    }
}
