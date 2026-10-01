<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\Tecnico;
use App\Models\User;
use App\Support\Moduli;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Sposta un utente in un'altra organizzazione, con il suo lavoro.
 *
 * Cambiare `organization_id` all'utente non basta, e non per pigrizia del
 * modello: cantieri, anagrafiche e configurazione **appartengono
 * all'organizzazione**, non a chi li ha creati. Spostarli vuol dire decidere,
 * per ognuno, se se ne va, se resta o se si sdoppia. Le regole sono queste, e
 * sono tutte qui perché chi legge il piano a vuoto le deve poter ritrovare:
 *
 * **I cantieri.** Partono quelli di cui l'utente è proprietario. Quelli che gli
 * erano stati condivisi da altri restano a chi li possiede, e l'utente li perde.
 *
 * **Le condivisioni.** Sui cantieri che partono si tolgono tutte quelle con
 * altri utenti: sono persone dell'organizzazione di partenza, e continuerebbero
 * a vedere dati di un'altra organizzazione.
 *
 * **Imprese, artigiani e tecnici.** Sono dell'organizzazione e condivisi fra i
 * suoi cantieri. Si portano quelli usati dai cantieri che partono — associati,
 * incaricati di una lavorazione, fornitori di un preventivo, presenti a un
 * verbale, autori di un documento — più le imprese e gli artigiani di cui
 * l'utente è proprietario. Poi, uno per uno:
 *
 * - **si sposta** chi di là non serve più a nessuno: nessun cantiere che resta
 *   lo usa e — per imprese e artigiani — nessun altro utente ce l'ha condiviso;
 * - **si copia** chi serve ancora anche di là. L'originale resta dov'è, intatto,
 *   e i cantieri che partono puntano alla copia. I documenti che l'anagrafica
 *   porta per conto suo — il DURC caricato dalla sua scheda — si copiano anche
 *   loro, **file compreso**: due schede con lo stesso file sotto vorrebbero dire
 *   che eliminarne una lascia l'altra con un collegamento rotto.
 *
 * Un tecnico che è un collega dell'organizzazione di partenza si copia sempre:
 * il collega resta. Il tecnico che è l'utente stesso segue l'utente; se di là
 * serve ancora, la sua scheda resta ma senza il legame con l'accesso, come
 * quella di chiunque sia uscito dallo studio.
 *
 * **Tipi di documento, mansioni, etichette.** Ogni organizzazione ha i suoi. Si
 * abbinano per nome — e per ambito, i tipi di documento — a quelli della
 * destinazione, e quelli che mancano si creano. Gli originali non si toccano.
 *
 * **Chi resta indietro.** Un promemoria non ancora partito scritto da un collega
 * che resta passa all'utente: altrimenti al collega arriverebbe l'avviso di una
 * lavorazione che non può più aprire. Le cose ancora da fare assegnate a chi
 * resta tornano senza incaricato. Autori di note, verbali e commenti invece
 * restano quelli che erano: sono la storia, e il nome si legge lo stesso.
 *
 * **Quello che non si tocca.** Il registro delle attività resta
 * all'organizzazione di partenza: racconta cosa è successo lì. Le notifiche già
 * recapitate ai colleghi restano, e mostrano la lavorazione senza più il
 * collegamento al cantiere. I file dei cantieri non si spostano: non stanno in
 * cartelle per organizzazione.
 *
 * Tutto succede in una transazione: o si sposta tutto o non si sposta niente, e
 * i file copiati prima di un errore vengono cancellati.
 *
 * ## Chi aggiunge una funzione aggiorna anche questo
 *
 * Qui le tabelle sono elencate a mano. Una tabella nuova che punta a
 * un'anagrafica, a un utente o alla configurazione dell'organizzazione, e che
 * questo servizio non conosce, viene spostata a metà **senza nessun errore**.
 * È lo stesso elenco da tenere aggiornato di EsportazioneCantiere ed
 * EliminazioneCantiere; la lista di cosa guardare sta in
 * docs/spostare-un-utente.md, sezione «Quando si aggiunge una funzione».
 */
class SpostamentoUtente
{
    /** Le anagrafiche condivisibili, con le tabelle che le riguardano. */
    private const ANAGRAFICHE = [
        'impresa' => ['tabella' => 'imprese', 'pivotCantiere' => 'cantiere_impresa', 'pivotUtenti' => 'impresa_user', 'pivotVerbali' => 'verbale_impresa', 'colonna' => 'impresa_id'],
        'artigiano' => ['tabella' => 'artigiani', 'pivotCantiere' => 'cantiere_artigiano', 'pivotUtenti' => 'artigiano_user', 'pivotVerbali' => 'verbale_artigiano', 'colonna' => 'artigiano_id'],
        'tecnico' => ['tabella' => 'tecnici', 'pivotCantiere' => 'cantiere_tecnico', 'pivotUtenti' => null, 'pivotVerbali' => null, 'colonna' => 'tecnico_id'],
    ];

    /** Le colonne dei cantieri che puntano a un tecnico. */
    private const FIGURE = ['direttore_lavori_tecnico_id', 'csp_tecnico_id', 'cse_tecnico_id'];

    /** @var list<string> file copiati durante l'esecuzione, da togliere se qualcosa va storto */
    private array $fileCopiati = [];

    // =====================================================================
    // Il piano: cosa succederebbe, senza scrivere niente
    // =====================================================================

    /**
     * @return array<string, mixed>
     */
    public function pianifica(User $utente, Organization $destinazione): array
    {
        $origine = $utente->organization_id;

        if ($origine === null) {
            throw new RuntimeException("L'utente {$utente->email} non appartiene a nessuna organizzazione.");
        }

        if ((int) $origine === (int) $destinazione->id) {
            throw new RuntimeException("L'utente {$utente->email} è già nell'organizzazione «{$destinazione->nome}».");
        }

        $cantieri = DB::table('cantiere_user')
            ->join('cantieri', 'cantieri.id', '=', 'cantiere_user.cantiere_id')
            ->where('cantiere_user.user_id', $utente->id)
            ->where('cantiere_user.role', 'owner')
            ->where('cantieri.organization_id', $origine)
            ->orderBy('cantieri.nome')
            ->pluck('cantieri.nome', 'cantieri.id')
            ->all();

        $idCantieri = array_map('intval', array_keys($cantieri));

        $restano = DB::table('cantieri')
            ->where('organization_id', $origine)
            ->whereNotIn('id', $idCantieri ?: [0])
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $anagrafiche = [];

        foreach (array_keys(self::ANAGRAFICHE) as $tipo) {
            $anagrafiche[$tipo] = $this->decidiAnagrafiche($tipo, $utente, $origine, $idCantieri, $restano);
        }

        return [
            'utente' => ['id' => $utente->id, 'nome' => $utente->name, 'email' => $utente->email, 'ruolo' => $utente->ruolo()->etichetta()],
            'origine' => ['id' => (int) $origine, 'nome' => DB::table('organizations')->where('id', $origine)->value('nome')],
            'destinazione' => ['id' => $destinazione->id, 'nome' => $destinazione->nome, 'attiva' => (bool) $destinazione->attiva],
            'cantieri' => $cantieri,
            'cantieri_persi' => DB::table('cantiere_user')
                ->join('cantieri', 'cantieri.id', '=', 'cantiere_user.cantiere_id')
                ->where('cantiere_user.user_id', $utente->id)
                ->where('cantiere_user.role', '<>', 'owner')
                ->where('cantieri.organization_id', $origine)
                ->orderBy('cantieri.nome')
                ->pluck('cantieri.nome', 'cantieri.id')
                ->all(),
            'condivisioni_tolte' => DB::table('cantiere_user')
                ->join('users', 'users.id', '=', 'cantiere_user.user_id')
                ->join('cantieri', 'cantieri.id', '=', 'cantiere_user.cantiere_id')
                ->whereIn('cantiere_user.cantiere_id', $idCantieri ?: [0])
                ->where('cantiere_user.user_id', '<>', $utente->id)
                ->orderBy('cantieri.nome')
                ->get(['cantieri.nome as cantiere', 'users.name as utente'])
                ->map(fn ($r) => "{$r->cantiere} — {$r->utente}")
                ->all(),
            'anagrafiche' => $anagrafiche,
            'tipi_documento' => $this->abbinamenti(
                'document_types',
                $this->tipiDocumentoUsati($idCantieri, $anagrafiche),
                $destinazione->id,
                ['nome', 'scope'],
            ),
            'mansioni' => $this->abbinamenti(
                'mansioni',
                $this->mansioniUsate($anagrafiche),
                $destinazione->id,
                ['nome'],
            ),
            'etichette' => $this->abbinamenti(
                'etichette_da_fare',
                DB::table('etichette_cose_da_fare')
                    ->join('cose_da_fare', 'cose_da_fare.id', '=', 'etichette_cose_da_fare.cosa_da_fare_id')
                    ->whereIn('cose_da_fare.cantiere_id', $idCantieri ?: [0])
                    ->distinct()
                    ->pluck('etichette_cose_da_fare.etichetta_da_fare_id')
                    ->all(),
                $destinazione->id,
                ['nome'],
            ),
            'promemoria_riassegnati' => DB::table('lavorazione_promemoria')
                ->join('lavorazioni', 'lavorazioni.id', '=', 'lavorazione_promemoria.lavorazione_id')
                ->join('gantt', 'gantt.id', '=', 'lavorazioni.gantt_id')
                ->join('users', 'users.id', '=', 'lavorazione_promemoria.creato_da')
                ->whereIn('gantt.cantiere_id', $idCantieri ?: [0])
                ->whereNull('lavorazione_promemoria.inviato_il')
                ->where('lavorazione_promemoria.creato_da', '<>', $utente->id)
                ->get(['lavorazione_promemoria.id', 'lavorazioni.nome as lavorazione', 'users.name as autore'])
                ->map(fn ($r) => ['id' => (int) $r->id, 'descrizione' => "{$r->lavorazione} — scritto da {$r->autore}"])
                ->all(),
            'incarichi_tolti' => DB::table('cose_da_fare')
                ->join('users', 'users.id', '=', 'cose_da_fare.assegnato_a')
                ->whereIn('cose_da_fare.cantiere_id', $idCantieri ?: [0])
                ->whereNull('cose_da_fare.fatto_il')
                ->where('cose_da_fare.assegnato_a', '<>', $utente->id)
                ->get(['cose_da_fare.id', 'cose_da_fare.testo', 'users.name as incaricato'])
                ->map(fn ($r) => ['id' => (int) $r->id, 'descrizione' => Str::limit($r->testo, 60)." — era di {$r->incaricato}"])
                ->all(),
            'moduli_persi' => $this->moduliPersi($utente, $destinazione),
        ];
    }

    /**
     * Le anagrafiche di un tipo che l'utente si porta dietro, ognuna con la
     * decisione presa: spostarla o copiarla, e perché.
     *
     * @param  list<int>  $cantieri  quelli che partono
     * @param  list<int>  $restano  quelli che restano all'organizzazione di partenza
     * @return list<array{id: int, nome: string, azione: string, motivo: string}>
     */
    private function decidiAnagrafiche(string $tipo, User $utente, int $origine, array $cantieri, array $restano): array
    {
        $conf = self::ANAGRAFICHE[$tipo];

        $ids = $this->riferimenti($tipo, $cantieri);

        // Imprese e artigiani dell'utente, anche se nessun cantiere che parte li
        // usa: sono la sua rubrica, e se la porta.
        if ($conf['pivotUtenti'] !== null) {
            $ids = array_merge($ids, DB::table($conf['pivotUtenti'])
                ->join($conf['tabella'], "{$conf['tabella']}.id", '=', "{$conf['pivotUtenti']}.{$conf['colonna']}")
                ->where("{$conf['pivotUtenti']}.user_id", $utente->id)
                ->where("{$conf['pivotUtenti']}.role", 'owner')
                ->where("{$conf['tabella']}.organization_id", $origine)
                ->pluck("{$conf['tabella']}.id")
                ->all());
        }

        // Il tecnico che è l'utente stesso segue sempre l'utente.
        if ($tipo === 'tecnico') {
            $ids = array_merge($ids, DB::table('tecnici')
                ->where('organization_id', $origine)
                ->where('user_id', $utente->id)
                ->pluck('id')
                ->all());
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));

        if ($ids === []) {
            return [];
        }

        $usatiDiLa = array_flip($this->riferimenti($tipo, $restano));

        $righe = DB::table($conf['tabella'])
            ->whereIn('id', $ids)
            ->where('organization_id', $origine)
            ->get();

        $decisioni = [];

        foreach ($righe as $riga) {
            $nome = $tipo === 'impresa' ? $riga->ragione_sociale : trim("{$riga->cognome} {$riga->nome}");
            $motivi = [];

            $utenteStesso = $tipo === 'tecnico' && (int) $riga->user_id === $utente->id;

            if (isset($usatiDiLa[$riga->id])) {
                $motivi[] = $utenteStesso
                    ? 'è l\'utente stesso, ma è ancora usato da cantieri che restano: di là la scheda resta senza il legame con l\'accesso'
                    : 'usato anche da cantieri che restano';
            }

            if ($conf['pivotUtenti'] !== null && DB::table($conf['pivotUtenti'])
                ->where($conf['colonna'], $riga->id)
                ->where('user_id', '<>', $utente->id)
                ->exists()) {
                $motivi[] = 'condiviso con altri utenti, che tengono l\'originale';
            }

            if ($tipo === 'tecnico' && $riga->user_id !== null && (int) $riga->user_id !== $utente->id) {
                $motivi[] = 'è un collega che resta';
            }

            $decisioni[] = [
                'id' => (int) $riga->id,
                'nome' => $nome,
                'azione' => $motivi === [] ? 'sposta' : 'copia',
                'motivo' => $motivi === [] ? 'non serve più all\'organizzazione di partenza' : implode(', ', $motivi),
                'utente_stesso' => $utenteStesso,
            ];
        }

        usort($decisioni, fn ($a, $b) => strcasecmp($a['nome'], $b['nome']));

        return $decisioni;
    }

    /**
     * Gli id di un tipo di anagrafica a cui un gruppo di cantieri fa riferimento,
     * da qualunque parte.
     *
     * @param  list<int>  $cantieri
     * @return list<int>
     */
    private function riferimenti(string $tipo, array $cantieri): array
    {
        if ($cantieri === []) {
            return [];
        }

        $conf = self::ANAGRAFICHE[$tipo];

        $ids = DB::table($conf['pivotCantiere'])->whereIn('cantiere_id', $cantieri)->pluck($conf['colonna'])->all();

        $ids = array_merge($ids, DB::table('lavorazioni')
            ->join('gantt', 'gantt.id', '=', 'lavorazioni.gantt_id')
            ->whereIn('gantt.cantiere_id', $cantieri)
            ->where('lavorazioni.assegnatario_type', $tipo)
            ->pluck('lavorazioni.assegnatario_id')
            ->all());

        if ($tipo === 'tecnico') {
            foreach (self::FIGURE as $colonna) {
                $ids = array_merge($ids, DB::table('cantieri')->whereIn('id', $cantieri)->whereNotNull($colonna)->pluck($colonna)->all());
            }
        } else {
            $ids = array_merge(
                $ids,
                DB::table('documents')->whereIn('cantiere_id', $cantieri)->where('documentable_type', $tipo)->pluck('documentable_id')->all(),
                DB::table('preventivi')->whereIn('cantiere_id', $cantieri)->where('fornitore_type', $tipo)->pluck('fornitore_id')->all(),
                DB::table($conf['pivotVerbali'])
                    ->join('verbali', 'verbali.id', '=', "{$conf['pivotVerbali']}.verbale_id")
                    ->whereIn('verbali.cantiere_id', $cantieri)
                    ->pluck("{$conf['pivotVerbali']}.{$conf['colonna']}")
                    ->all(),
            );
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * I tipi di documento usati da quello che parte: i documenti dei cantieri e
     * quelli che le anagrafiche portano per conto loro.
     *
     * @return list<int>
     */
    private function tipiDocumentoUsati(array $cantieri, array $anagrafiche): array
    {
        $ids = DB::table('documents')
            ->whereNotNull('document_type_id')
            ->where(function ($q) use ($cantieri, $anagrafiche) {
                $q->whereIn('cantiere_id', $cantieri ?: [0])
                    ->orWhere(fn ($q2) => $q2->where('documentable_type', 'cantiere')->whereIn('documentable_id', $cantieri ?: [0]));

                foreach (['impresa', 'artigiano'] as $tipo) {
                    $q->orWhere(fn ($q2) => $q2
                        ->whereNull('cantiere_id')
                        ->where('documentable_type', $tipo)
                        ->whereIn('documentable_id', array_column($anagrafiche[$tipo], 'id') ?: [0]));
                }
            })
            ->distinct()
            ->pluck('document_type_id')
            ->all();

        return array_map('intval', $ids);
    }

    /** @return list<int> */
    private function mansioniUsate(array $anagrafiche): array
    {
        $ids = [];

        foreach (['impresa', 'artigiano'] as $tipo) {
            $ids = array_merge($ids, DB::table('mansionabili')
                ->where('mansionabile_type', $tipo)
                ->whereIn('mansionabile_id', array_column($anagrafiche[$tipo], 'id') ?: [0])
                ->pluck('mansione_id')
                ->all());
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * Per ogni voce di configurazione usata, quella che le corrisponde nella
     * destinazione — o `null` se va creata.
     *
     * @param  list<int>  $ids
     * @param  list<string>  $chiavi  le colonne che la identificano per nome
     * @return list<array{id: int, nome: string, destinazione: int|null}>
     */
    private function abbinamenti(string $tabella, array $ids, int $destinazione, array $chiavi): array
    {
        return DB::table($tabella)
            ->whereIn('id', $ids ?: [0])
            ->orderBy('nome')
            ->get()
            ->map(function ($riga) use ($tabella, $destinazione, $chiavi) {
                $query = DB::table($tabella)->where('organization_id', $destinazione);

                foreach ($chiavi as $chiave) {
                    $query->where($chiave, $riga->{$chiave});
                }

                return [
                    'id' => (int) $riga->id,
                    'nome' => isset($riga->scope) ? "{$riga->nome} ({$riga->scope})" : $riga->nome,
                    'destinazione' => $query->value('id'),
                ];
            })
            ->all();
    }

    /** @return list<string> */
    private function moduliPersi(User $utente, Organization $destinazione): array
    {
        $prima = $utente->moduliAttivi();

        if ($utente->isSuperadmin()) {
            return [];
        }

        $dopo = array_merge(Moduli::chiaviCore(), array_intersect(
            DB::table('module_organization')->where('organization_id', $destinazione->id)->where('attivo', true)->pluck('module')->all(),
            DB::table('module_user')->where('user_id', $utente->id)->where('attivo', true)->pluck('module')->all(),
        ));

        return array_values(array_diff($prima, $dopo));
    }

    // =====================================================================
    // L'esecuzione
    // =====================================================================

    /**
     * Esegue un piano calcolato da `pianifica()`.
     *
     * Il piano si ricalcola qui dentro, in transazione, invece di fidarsi di
     * quello mostrato: fra la prova a vuoto e l'esecuzione qualcuno può aver
     * condiviso un cantiere o aggiunto un'impresa.
     *
     * @return array<string, mixed> il piano effettivamente eseguito
     */
    public function esegui(User $utente, Organization $destinazione): array
    {
        $this->fileCopiati = [];

        try {
            return DB::transaction(function () use ($utente, $destinazione) {
                $piano = $this->pianifica($utente, $destinazione);
                $o2 = $destinazione->id;
                $cantieri = array_map('intval', array_keys($piano['cantieri']));

                // 1. La configurazione che manca nella destinazione.
                $tipi = $this->creaMancanti('document_types', $piano['tipi_documento'], $o2);
                $mansioni = $this->creaMancanti('mansioni', $piano['mansioni'], $o2);
                $etichette = $this->creaMancanti('etichette_da_fare', $piano['etichette'], $o2);

                // 2. Le anagrafiche: spostate o copiate.
                $mappa = [];

                foreach (self::ANAGRAFICHE as $tipo => $conf) {
                    foreach ($piano['anagrafiche'][$tipo] as $voce) {
                        $mappa[$tipo][$voce['id']] = $voce['azione'] === 'sposta'
                            ? $this->spostaAnagrafica($tipo, $voce, $utente, $o2, $mansioni, $tipi)
                            : $this->copiaAnagrafica($tipo, $voce, $utente, $o2, $mansioni, $tipi);
                    }
                }

                // 3. I cantieri che partono puntano alle anagrafiche giuste.
                $this->ripuntaCantieri($cantieri, $mappa);

                // 4. I documenti dei cantieri prendono i tipi della destinazione.
                foreach ($tipi as $vecchio => $nuovo) {
                    DB::table('documents')
                        ->where('document_type_id', $vecchio)
                        ->where(fn ($q) => $q
                            ->whereIn('cantiere_id', $cantieri ?: [0])
                            ->orWhere(fn ($q2) => $q2->where('documentable_type', 'cantiere')->whereIn('documentable_id', $cantieri ?: [0])))
                        ->update(['document_type_id' => $nuovo]);
                }

                // 5. Le etichette delle cose da fare.
                foreach ($etichette as $vecchia => $nuova) {
                    DB::table('etichette_cose_da_fare')
                        ->where('etichetta_da_fare_id', $vecchia)
                        ->whereIn('cosa_da_fare_id', DB::table('cose_da_fare')->whereIn('cantiere_id', $cantieri ?: [0])->select('id'))
                        ->update(['etichetta_da_fare_id' => $nuova]);
                }

                // 6. Condivisioni: via quelle con chi resta, via quelle dell'utente
                //    sui cantieri che restano.
                DB::table('cantiere_user')->whereIn('cantiere_id', $cantieri ?: [0])->where('user_id', '<>', $utente->id)->delete();
                DB::table('cantiere_user')->where('user_id', $utente->id)->whereIn('cantiere_id', array_keys($piano['cantieri_persi']) ?: [0])->delete();

                // 7. I cantieri.
                DB::table('cantieri')->whereIn('id', $cantieri ?: [0])->update(['organization_id' => $o2, 'updated_at' => now()]);

                // 8. Chi resta indietro non riceve avvisi di lavori che non vede.
                DB::table('lavorazione_promemoria')->whereIn('id', array_column($piano['promemoria_riassegnati'], 'id') ?: [0])
                    ->update(['creato_da' => $utente->id, 'updated_at' => now()]);
                DB::table('cose_da_fare')->whereIn('id', array_column($piano['incarichi_tolti'], 'id') ?: [0])
                    ->update(['assegnato_a' => null, 'updated_at' => now()]);

                // 9. L'utente, e la sua scheda fra i tecnici della destinazione:
                //    se di là non ne aveva una, qui la crea come per ogni accesso
                //    nuovo (vedi Tecnico::perUtente).
                DB::table('users')->where('id', $utente->id)->update(['organization_id' => $o2, 'updated_at' => now()]);
                Tecnico::perUtente(User::query()->findOrFail($utente->id));

                return $piano;
            });
        } catch (Throwable $e) {
            foreach ($this->fileCopiati as $percorso) {
                Storage::disk('public')->delete($percorso);
            }

            throw $e;
        }
    }

    /**
     * Crea nella destinazione le voci di configurazione che non ci sono.
     *
     * @return array<int, int> id di partenza => id nella destinazione
     */
    private function creaMancanti(string $tabella, array $abbinamenti, int $destinazione): array
    {
        $mappa = [];

        foreach ($abbinamenti as $voce) {
            if ($voce['destinazione'] !== null) {
                $mappa[$voce['id']] = (int) $voce['destinazione'];
                continue;
            }

            $riga = (array) DB::table($tabella)->where('id', $voce['id'])->first();
            unset($riga['id']);
            $riga['organization_id'] = $destinazione;
            $riga['created_at'] = $riga['updated_at'] = now();

            $mappa[$voce['id']] = (int) DB::table($tabella)->insertGetId($riga);
        }

        return $mappa;
    }

    private function spostaAnagrafica(string $tipo, array $voce, User $utente, int $destinazione, array $mansioni, array $tipi): int
    {
        $conf = self::ANAGRAFICHE[$tipo];
        $id = $voce['id'];

        DB::table($conf['tabella'])->where('id', $id)->update(['organization_id' => $destinazione, 'updated_at' => now()]);

        if ($conf['pivotUtenti'] !== null) {
            DB::table($conf['pivotUtenti'])->where($conf['colonna'], $id)->where('user_id', '<>', $utente->id)->delete();
            $this->proprietario($conf, $id, $utente);

            foreach ($mansioni as $vecchia => $nuova) {
                DB::table('mansionabili')
                    ->where('mansionabile_type', $tipo)
                    ->where('mansionabile_id', $id)
                    ->where('mansione_id', $vecchia)
                    ->update(['mansione_id' => $nuova]);
            }

            // I documenti che l'anagrafica porta per conto suo vanno con lei, e
            // prendono i tipi della destinazione.
            foreach ($tipi as $vecchio => $nuovo) {
                DB::table('documents')
                    ->whereNull('cantiere_id')
                    ->where('documentable_type', $tipo)
                    ->where('documentable_id', $id)
                    ->where('document_type_id', $vecchio)
                    ->update(['document_type_id' => $nuovo]);
            }
        }

        return $id;
    }

    private function copiaAnagrafica(string $tipo, array $voce, User $utente, int $destinazione, array $mansioni, array $tipi): int
    {
        $conf = self::ANAGRAFICHE[$tipo];

        $riga = (array) DB::table($conf['tabella'])->where('id', $voce['id'])->first();
        unset($riga['id']);
        $riga['organization_id'] = $destinazione;
        $riga['created_at'] = $riga['updated_at'] = now();

        if ($tipo === 'tecnico') {
            // La copia di un collega che resta è, dall'altra parte, un esterno.
            // Quella dell'utente stesso invece è l'utente: il legame lo segue, e
            // l'originale, che resta, lo perde.
            if ($voce['utente_stesso']) {
                DB::table('tecnici')->where('id', $voce['id'])->update(['user_id' => null, 'updated_at' => now()]);
            } else {
                $riga['user_id'] = null;
            }
        }

        $nuovo = (int) DB::table($conf['tabella'])->insertGetId($riga);

        // Email e referenti vanno con la copia: sono polimorfi, senza foreign
        // key, e una copia senza contatti sarebbe un'impresa a cui non si sa
        // come scrivere. Chi si sposta invece li tiene da sé: l'id è lo stesso.
        foreach (['indirizzi_email', 'referenti'] as $tabellaContatti) {
            foreach (DB::table($tabellaContatti)->where('contattabile_type', $tipo)->where('contattabile_id', $voce['id'])->get() as $contatto) {
                $copia = (array) $contatto;
                unset($copia['id']);
                $copia['contattabile_id'] = $nuovo;
                DB::table($tabellaContatti)->insert($copia);
            }
        }

        if ($conf['pivotUtenti'] === null) {
            return $nuovo;
        }

        $this->proprietario($conf, $nuovo, $utente);
        $this->lasciaOriginale($tipo, $voce['id'], $utente);

        foreach (DB::table('mansionabili')->where('mansionabile_type', $tipo)->where('mansionabile_id', $voce['id'])->get() as $m) {
            DB::table('mansionabili')->insert([
                'mansione_id' => $mansioni[$m->mansione_id] ?? $m->mansione_id,
                'mansionabile_type' => $tipo,
                'mansionabile_id' => $nuovo,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // I documenti dell'anagrafica, file compreso.
        $documenti = DB::table('documents')
            ->whereNull('cantiere_id')
            ->where('documentable_type', $tipo)
            ->where('documentable_id', $voce['id'])
            ->get();

        foreach ($documenti as $documento) {
            $copia = (array) $documento;
            unset($copia['id']);
            $copia['documentable_id'] = $nuovo;
            $copia['document_type_id'] = $documento->document_type_id === null
                ? null
                : ($tipi[$documento->document_type_id] ?? $documento->document_type_id);
            $copia['file_path'] = $this->copiaFile($documento->file_path);

            DB::table('documents')->insert($copia);
        }

        return $nuovo;
    }

    /**
     * L'originale di una copia resta di chi è rimasto.
     *
     * L'utente se ne va con la copia, quindi dall'originale si toglie: una
     * condivisione con una persona di un'altra organizzazione non vuol dire
     * niente. Poi l'originale deve restare di qualcuno, o nessuno potrebbe più
     * condividerlo né trovarlo nella propria anagrafica:
     *
     * - se c'è ancora chi ce l'ha condiviso, il più anziano ne diventa
     *   proprietario;
     * - se non c'è nessuno, lo diventano i proprietari dei cantieri che restano
     *   e lo usano — sono loro ad averne bisogno, ed è per loro che è rimasto.
     */
    private function lasciaOriginale(string $tipo, int $id, User $utente): void
    {
        $conf = self::ANAGRAFICHE[$tipo];
        $pivot = $conf['pivotUtenti'];

        DB::table($pivot)->where($conf['colonna'], $id)->where('user_id', $utente->id)->delete();

        if (DB::table($pivot)->where($conf['colonna'], $id)->where('role', 'owner')->exists()) {
            return;
        }

        $erede = DB::table($pivot)->where($conf['colonna'], $id)->orderBy('created_at')->orderBy('id')->first();

        if ($erede !== null) {
            DB::table($pivot)->where('id', $erede->id)->update([
                'role' => 'owner',
                'capabilities' => json_encode(['condividi']),
                'updated_at' => now(),
            ]);

            return;
        }

        $origine = (int) DB::table($conf['tabella'])->where('id', $id)->value('organization_id');
        $cantieri = DB::table('cantieri')->where('organization_id', $origine)->pluck('id')->map(fn ($c) => (int) $c)->all();

        // Gli stessi riferimenti con cui si è deciso di copiarla, ma sui cantieri
        // rimasti — che a questo punto sono tutti quelli dell'organizzazione.
        $usata = array_filter($cantieri, fn ($c) => in_array($id, $this->riferimenti($tipo, [$c]), true));

        $proprietari = DB::table('cantiere_user')
            ->whereIn('cantiere_id', $usata ?: [0])
            ->where('role', 'owner')
            ->where('user_id', '<>', $utente->id)
            ->distinct()
            ->pluck('user_id');

        foreach ($proprietari as $proprietario) {
            DB::table($pivot)->insert([
                $conf['colonna'] => $id,
                'user_id' => $proprietario,
                'role' => 'owner',
                'capabilities' => json_encode(['condividi']),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /** L'utente dev'essere proprietario di quello che si porta dietro. */
    private function proprietario(array $conf, int $id, User $utente): void
    {
        DB::table($conf['pivotUtenti'])->updateOrInsert(
            [$conf['colonna'] => $id, 'user_id' => $utente->id],
            ['role' => 'owner', 'capabilities' => json_encode(['condividi']), 'updated_at' => now(), 'created_at' => now()],
        );
    }

    private function copiaFile(?string $percorso): ?string
    {
        if ($percorso === null || ! Storage::disk('public')->exists($percorso)) {
            return $percorso === null ? null : $percorso;
        }

        $estensione = pathinfo($percorso, PATHINFO_EXTENSION);
        $nuovo = dirname($percorso).'/'.Str::random(40).($estensione !== '' ? ".{$estensione}" : '');

        Storage::disk('public')->copy($percorso, $nuovo);
        $this->fileCopiati[] = $nuovo;

        return $nuovo;
    }

    /**
     * Ogni riferimento dei cantieri che partono a un'anagrafica copiata va alla
     * copia. Quelli alle anagrafiche spostate non cambiano: l'id è lo stesso.
     *
     * @param  array<string, array<int, int>>  $mappa
     */
    private function ripuntaCantieri(array $cantieri, array $mappa): void
    {
        if ($cantieri === []) {
            return;
        }

        foreach (self::ANAGRAFICHE as $tipo => $conf) {
            foreach ($mappa[$tipo] ?? [] as $vecchio => $nuovo) {
                if ($vecchio === $nuovo) {
                    continue;
                }

                DB::table($conf['pivotCantiere'])->whereIn('cantiere_id', $cantieri)->where($conf['colonna'], $vecchio)->update([$conf['colonna'] => $nuovo]);

                DB::table('lavorazioni')
                    ->whereIn('gantt_id', DB::table('gantt')->whereIn('cantiere_id', $cantieri)->select('id'))
                    ->where('assegnatario_type', $tipo)
                    ->where('assegnatario_id', $vecchio)
                    ->update(['assegnatario_id' => $nuovo]);

                // I contatti utili che puntano a un'anagrafica: vale per tutte
                // e tre, tecnici compresi, a differenza di documenti e
                // preventivi qui sotto.
                DB::table('contatti_cantiere')
                    ->whereIn('cantiere_id', $cantieri)
                    ->where('anagrafica_type', $tipo)
                    ->where('anagrafica_id', $vecchio)
                    ->update(['anagrafica_id' => $nuovo]);

                if ($tipo === 'tecnico') {
                    foreach (self::FIGURE as $colonna) {
                        DB::table('cantieri')->whereIn('id', $cantieri)->where($colonna, $vecchio)->update([$colonna => $nuovo]);
                    }

                    continue;
                }

                DB::table('documents')->whereIn('cantiere_id', $cantieri)->where('documentable_type', $tipo)->where('documentable_id', $vecchio)->update(['documentable_id' => $nuovo]);
                DB::table('preventivi')->whereIn('cantiere_id', $cantieri)->where('fornitore_type', $tipo)->where('fornitore_id', $vecchio)->update(['fornitore_id' => $nuovo]);
                DB::table($conf['pivotVerbali'])
                    ->whereIn('verbale_id', DB::table('verbali')->whereIn('cantiere_id', $cantieri)->select('id'))
                    ->where($conf['colonna'], $vecchio)
                    ->update([$conf['colonna'] => $nuovo]);
            }
        }
    }
}
