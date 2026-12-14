<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\Tecnico;
use App\Models\User;
use App\Support\Moduli;
use App\Support\Testo;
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
 * **Le condivisioni.** Sui cantieri che partono si tolgono quelle con i
 * colleghi che restano: continuerebbero a vedere dati di un'altra
 * organizzazione. Gli ospiti di altri studi invece restano (docs/ospiti.md):
 * erano già di fuori, e per loro cambia solo lo studio titolare. Gli inviti
 * ancora in attesa fatti dai colleghi si ritirano, perché porterebbero il loro
 * nome nel nuovo studio; quelli fatti dall'utente partono con lui.
 *
 * I cantieri di altri studi di cui l'utente è ospite non si toccano: lui li
 * vede in quanto persona, non in quanto membro del suo studio.
 *
 * **Imprese, artigiani e tecnici.** Sono **dello studio**, e lo studio se li
 * tiene: la rubrica la vede tutta l'organizzazione (vedi
 * `VisibileATuttaLOrganizzazione`), quindi non esiste un'impresa che se ne vada
 * perché «era di chi parte». Si guarda solo cosa serve ai cantieri in partenza —
 * associati, incaricati di una lavorazione, fornitori di un preventivo, presenti
 * a un verbale, autori di un documento, nominati fra i contatti utili — e di
 * quello si fa una **copia**. L'originale resta dov'è, intatto, e i cantieri che
 * partono puntano alla copia.
 *
 * I documenti che l'anagrafica porta per conto suo — il DURC caricato dalla sua
 * scheda — si copiano anche loro, **file compreso**: due schede con lo stesso
 * file sotto vorrebbero dire che eliminarne una lascia l'altra con un
 * collegamento rotto. Alla fine, da **tutta** la rubrica rimasta si toglie la
 * riga che diceva che quella scheda l'aveva creata l'utente: indicherebbe una
 * persona di un altro studio.
 *
 * L'unica cosa che se ne va davvero è la **scheda dell'utente fra i tecnici**,
 * che è una persona e non un contatto della rubrica: segue l'utente se di qua
 * non la usa più nessun cantiere, altrimenti resta — senza il legame con
 * l'accesso, come quella di chiunque sia uscito dallo studio — e di là ne nasce
 * una copia.
 *
 * **Tipi di documento, mansioni, etichette, categorie delle note.** Ogni
 * organizzazione ha i suoi. Si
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
    private const FIGURE = ['direttore_lavori_tecnico_id', 'csp_tecnico_id', 'cse_tecnico_id', 'rup_tecnico_id'];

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
                ->where('users.organization_id', $origine)
                ->orderBy('cantieri.nome')
                ->get(['cantieri.nome as cantiere', 'users.name as utente'])
                ->map(fn ($r) => "{$r->cantiere} — {$r->utente}")
                ->all(),
            'inviti_ritirati' => DB::table('cantiere_inviti')
                ->join('cantieri', 'cantieri.id', '=', 'cantiere_inviti.cantiere_id')
                ->whereIn('cantiere_inviti.cantiere_id', $idCantieri ?: [0])
                ->where(fn ($q) => $q->whereNull('cantiere_inviti.invitato_da')->orWhere('cantiere_inviti.invitato_da', '<>', $utente->id))
                ->orderBy('cantieri.nome')
                ->get(['cantiere_inviti.id', 'cantieri.nome as cantiere', 'cantiere_inviti.email'])
                ->map(fn ($r) => ['id' => (int) $r->id, 'voce' => "{$r->cantiere} — {$r->email}"])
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
            // Le categorie delle note dei cantieri che partono: ogni nota ne ha
            // una, e di là deve trovarne una con lo stesso nome.
            'categorie_nota' => $this->abbinamenti(
                'categorie_nota',
                DB::table('note_cantiere')
                    ->whereIn('cantiere_id', $idCantieri ?: [0])
                    ->whereNotNull('categoria_nota_id')
                    ->distinct()
                    ->pluck('categoria_nota_id')
                    ->all(),
                $destinazione->id,
                ['nome'],
            ),
            // Le voci della libreria PSC da cui vengono le lavorazioni e gli
            // interventi dei piani che partono. Le voci dei piani sono copie e
            // partono comunque intere; questo serve solo a non far puntare
            // `voce_libreria_id` alla libreria di un altro studio, che di là
            // non si apre. Si abbinano per specie e nome, e quelle che mancano
            // si creano: è lavoro di chi parte, come una mansione.
            //
            // I testi riscritti dallo studio invece non si portano: un piano in
            // bozza, di là, legge quelli del nuovo studio — che è la sua voce
            // verso le imprese. Le revisioni emesse sono congelate e non
            // cambiano.
            'voci_libreria' => $this->abbinamenti(
                'voci_libreria',
                DB::table('voci_piano')
                    ->join('piani_sicurezza', 'piani_sicurezza.id', '=', 'voci_piano.piano_sicurezza_id')
                    ->whereIn('piani_sicurezza.cantiere_id', $idCantieri ?: [0])
                    ->whereNotNull('voci_piano.voce_libreria_id')
                    ->distinct()
                    ->pluck('voci_piano.voce_libreria_id')
                    ->all(),
                $destinazione->id,
                ['tipo', 'nome'],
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
            // I programmi lavori dei cantieri che partono, se ne rispondeva un
            // collega che resta: di là non lo vedrebbe più, e i ritardi non
            // arriverebbero a nessuno. Passano a chi se li porta dietro.
            'diagrammi_riassegnati' => DB::table('gantt')
                ->join('users', 'users.id', '=', 'gantt.responsabile_id')
                ->whereIn('gantt.cantiere_id', $idCantieri ?: [0])
                ->where('gantt.responsabile_id', '<>', $utente->id)
                ->get(['gantt.id', 'gantt.nome', 'users.name as responsabile'])
                ->map(fn ($r) => ['id' => (int) $r->id, 'descrizione' => "{$r->nome} — ne rispondeva {$r->responsabile}"])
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

        // Solo quello che i cantieri in partenza usano davvero. Un'impresa che
        // l'utente ha scritto ma che nessuno di quei cantieri tocca non c'entra
        // con questo trasloco: è nella rubrica dello studio, e lì resta.
        $ids = $this->riferimenti($tipo, $cantieri);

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

            $utenteStesso = $tipo === 'tecnico' && (int) $riga->user_id === $utente->id;

            // L'unica cosa che se ne va davvero è la scheda dell'utente fra i
            // tecnici, e solo se di qua non la usa più nessuno: è una persona,
            // non un contatto della rubrica, e tenere la scheda di chi è uscito
            // senza che compaia da nessuna parte vorrebbe dire solo una riga in
            // più nell'elenco.
            if ($utenteStesso && ! isset($usatiDiLa[$riga->id])) {
                $decisioni[] = [
                    'id' => (int) $riga->id,
                    'nome' => $nome,
                    'azione' => 'sposta',
                    'motivo' => 'è la scheda dell\'utente, e di qua non la usa più nessun cantiere',
                    'utente_stesso' => true,
                ];

                continue;
            }

            $decisioni[] = [
                'id' => (int) $riga->id,
                'nome' => $nome,
                'azione' => 'copia',
                'motivo' => match (true) {
                    $utenteStesso => 'è la scheda dell\'utente, ma la usano ancora cantieri che restano: di qua resta senza il legame con l\'accesso',
                    $tipo === 'tecnico' && $riga->user_id !== null => 'è un collega che resta',
                    default => 'l\'anagrafica è dello studio: l\'originale resta a chi resta',
                },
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

        // I contatti utili del cantiere: vale per tutte e tre le anagrafiche.
        // `ripuntaCantieri` li ripunta già, ma se non si contano qui un'impresa
        // che un cantiere nomina **solo** fra i suoi contatti utili non viene
        // portata, e quella riga resta a indicare un'anagrafica di un'altra
        // organizzazione.
        $ids = array_merge($ids, DB::table('contatti_cantiere')
            ->whereIn('cantiere_id', $cantieri)
            ->where('anagrafica_type', $tipo)
            ->pluck('anagrafica_id')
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
                $categorie = $this->creaMancanti('categorie_nota', $piano['categorie_nota'], $o2);
                $vociLibreria = $this->creaMancanti('voci_libreria', $piano['voci_libreria'], $o2);

                // 2. Le anagrafiche: spostate o copiate.
                $mappa = [];

                foreach (array_keys(self::ANAGRAFICHE) as $tipo) {
                    foreach ($piano['anagrafiche'][$tipo] as $voce) {
                        $mappa[$tipo][$voce['id']] = $voce['azione'] === 'sposta'
                            ? $this->spostaAnagrafica($tipo, $voce, $utente, $o2, $mansioni, $tipi)
                            : $this->copiaAnagrafica($tipo, $voce, $utente, $o2, $mansioni, $tipi);
                    }
                }

                // 3. I cantieri che partono puntano alle anagrafiche giuste.
                $this->ripuntaCantieri($cantieri, $mappa);
                $this->ripuntaCitazioni($cantieri, $mappa);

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

                // 5b. Le categorie delle note.
                foreach ($categorie as $vecchia => $nuova) {
                    DB::table('note_cantiere')
                        ->where('categoria_nota_id', $vecchia)
                        ->whereIn('cantiere_id', $cantieri ?: [0])
                        ->update(['categoria_nota_id' => $nuova]);
                }

                // 5c. Le voci dei piani PSC e fascicolo ricordano da quale voce
                //     della libreria vengono: quella della destinazione.
                foreach ($vociLibreria as $vecchia => $nuova) {
                    DB::table('voci_piano')
                        ->where('voce_libreria_id', $vecchia)
                        ->whereIn('piano_sicurezza_id', DB::table('piani_sicurezza')->whereIn('cantiere_id', $cantieri ?: [0])->select('id'))
                        ->update(['voce_libreria_id' => $nuova]);
                }

                // 6. Condivisioni: via quelle con chi resta (gli ospiti di altri
                //    studi no), via gli inviti dei colleghi, via quelle
                //    dell'utente sui cantieri che restano.
                DB::table('cantiere_user')->whereIn('cantiere_id', $cantieri ?: [0])->where('user_id', '<>', $utente->id)
                    ->whereIn('user_id', DB::table('users')->where('organization_id', $piano['origine']['id'])->select('id'))
                    ->delete();
                DB::table('cantiere_inviti')->whereIn('id', array_column($piano['inviti_ritirati'], 'id') ?: [0])->delete();
                DB::table('cantiere_user')->where('user_id', $utente->id)->whereIn('cantiere_id', array_keys($piano['cantieri_persi']) ?: [0])->delete();

                // 7. I cantieri.
                DB::table('cantieri')->whereIn('id', $cantieri ?: [0])->update(['organization_id' => $o2, 'updated_at' => now()]);

                // 8. Chi resta indietro non riceve avvisi di lavori che non vede.
                DB::table('lavorazione_promemoria')->whereIn('id', array_column($piano['promemoria_riassegnati'], 'id') ?: [0])
                    ->update(['creato_da' => $utente->id, 'updated_at' => now()]);
                DB::table('cose_da_fare')->whereIn('id', array_column($piano['incarichi_tolti'], 'id') ?: [0])
                    ->update(['assegnato_a' => null, 'updated_at' => now()]);
                DB::table('gantt')->whereIn('id', array_column($piano['diagrammi_riassegnati'], 'id') ?: [0])
                    ->update(['responsabile_id' => $utente->id, 'updated_at' => now()]);
                // E quelli che restano, se ne rispondeva lui, tornano senza
                // responsabile: ricadono sul proprietario del cantiere (vedi
                // `Gantt::diCuiRisponde`).
                DB::table('gantt')->where('responsabile_id', $utente->id)->whereNotIn('cantiere_id', $cantieri ?: [0])
                    ->update(['responsabile_id' => null, 'updated_at' => now()]);

                // 9. La rubrica che resta smette di indicare chi se ne va.
                $this->scollegaRubricaRimasta($utente, (int) $piano['origine']['id']);

                // 9b. Le sue segnalazioni lo seguono: sono sue, e di là deve
                //     continuare a vederne lo stato. Il ticket in Redmine non
                //     cambia — Redmine non sa niente degli studi.
                DB::table('segnalazioni')->where('user_id', $utente->id)
                    ->update(['organization_id' => $o2, 'updated_at' => now()]);

                // 9b'. Anche le sue cose da fare personali, con i collegamenti
                //      a Nextcloud e i loro elenchi: sono della persona, e
                //      non nominano niente dello studio che lascia.
                //      `updated_at` resta com'è: per gli elenchi è nella
                //      chiave della cache, e non è cambiato niente da leggere.
                foreach (['cose_personali', 'collegamenti_caldav', 'liste_caldav'] as $tabella) {
                    DB::table($tabella)->where('user_id', $utente->id)->update(['organization_id' => $o2]);
                }

                // 9c. La sua giornata lo segue da sola — impegni e calendari
                //     hanno solo `user_id` — ma un impegno legato a un cantiere
                //     che resta di qua smette di puntarci: di là quel cantiere
                //     non lo vede più. Il titolo resta, è testo suo.
                DB::table('impegni_giornata')->where('user_id', $utente->id)
                    ->whereNotNull('cantiere_id')
                    ->whereNotIn('cantiere_id', $cantieri ?: [0])
                    ->update(['cantiere_id' => null, 'origine' => 'manuale', 'origine_id' => null, 'updated_at' => now()]);
                // Lo stesso per le telefonate.
                DB::table('telefonate_giornata')->where('user_id', $utente->id)
                    ->whereNotNull('cantiere_id')
                    ->whereNotIn('cantiere_id', $cantieri ?: [0])
                    ->update(['cantiere_id' => null, 'updated_at' => now()]);

                // 10. L'utente, e la sua scheda fra i tecnici della destinazione:
                //    se di là non ne aveva una, qui la crea come per ogni accesso
                //    nuovo (vedi Tecnico::perUtente).
                DB::table('users')->where('id', $utente->id)->update(['organization_id' => $o2, 'updated_at' => now()]);
                Tecnico::perUtente(User::query()->findOrFail($utente->id));

                // 11. I moduli che la destinazione non ha si perdono davvero
                //    (sono quelli del piano, `moduli_persi`): una concessione
                //    lasciata lì tornerebbe viva il giorno in cui il nuovo
                //    studio accendesse il modulo, senza che nessuno di là
                //    l'abbia decisa per questa persona.
                DB::table('module_user')->where('user_id', $utente->id)
                    ->whereNotIn('module', DB::table('module_organization')
                        ->where('organization_id', $o2)->where('attivo', true)->pluck('module')->all() ?: [''])
                    ->delete();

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

    /**
     * Sposta l'anagrafica di peso nell'organizzazione di destinazione.
     *
     * Oggi ci passa **solo la scheda dell'utente fra i tecnici**, quando di qua
     * non la usa più nessun cantiere: imprese e artigiani sono la rubrica dello
     * studio e si copiano sempre (vedi `decidiAnagrafiche`). Un tecnico non
     * porta mansioni né documenti, quindi non c'è altro da riportare — e il
     * pivot con gli utenti, che qui non esiste, non c'è da ripulire.
     */
    private function spostaAnagrafica(string $tipo, array $voce, User $utente, int $destinazione, array $mansioni, array $tipi): int
    {
        DB::table(self::ANAGRAFICHE[$tipo]['tabella'])
            ->where('id', $voce['id'])
            ->update(['organization_id' => $destinazione, 'updated_at' => now()]);

        return $voce['id'];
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
            // Timbro e firma, file compreso: come per i documenti, due schede
            // con lo stesso file sotto si toglierebbero il file a vicenda.
            $riga['timbro_path'] = $this->copiaFile($riga['timbro_path'] ?? null);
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
     * Quello che resta allo studio perde il legame con chi se n'è andato.
     *
     * Non c'è niente da riassegnare: le tre anagrafiche le vede tutta
     * l'organizzazione (vedi `VisibileATuttaLOrganizzazione`), e il pivot con
     * gli utenti dice soltanto **chi ha creato** la scheda. Finché diceva anche
     * chi la poteva vedere, togliere l'utente senza metterci qualcun altro
     * voleva dire far sparire quell'impresa dall'elenco di tutti; adesso
     * l'elenco non lo guarda più.
     *
     * Quelle righe però vanno tolte: indicherebbero una persona di un'altra
     * organizzazione, e il suo nome comparirebbe come proprietario — e nel
     * filtro per proprietario — di uno studio in cui non lavora più. Vale per
     * **tutta** la rubrica rimasta, non solo per gli originali di una copia:
     * un'impresa che l'utente aveva scritto e che nessun cantiere in partenza
     * usa non si muove di un millimetro, ed è proprio quella che resterebbe
     * intestata a lui per sempre.
     *
     * Resta una scheda senza creatore, che è la verità: chi l'aveva scritta se
     * n'è andato.
     */
    private function scollegaRubricaRimasta(User $utente, int $origine): void
    {
        foreach (self::ANAGRAFICHE as $conf) {
            if ($conf['pivotUtenti'] === null) {
                continue;
            }

            DB::table($conf['pivotUtenti'])
                ->where('user_id', $utente->id)
                ->whereIn($conf['colonna'], DB::table($conf['tabella'])->where('organization_id', $origine)->select('id'))
                ->delete();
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
    /**
     * Le citazioni con @ nei testi dei cantieri che partono puntano alle copie.
     *
     * Una citazione è `@[Nome](impresa:12)` dentro il testo (vedi
     * `Testo::CITAZIONE`): l'id è quello dell'anagrafica nello studio di
     * partenza, e di là aprirebbe una scheda che non si vede più. Si riscrivono
     * solo le righe che ne contengono una. I contatti utili con i dati loro
     * (`contatto:`) seguono il cantiere e non cambiano.
     *
     * Un'anagrafica citata che **non parte** — una della rubrica che sul
     * cantiere non è mai entrata, o che ne è stata tolta — non ha una copia a
     * cui puntare: la citazione resta come nome in chiaro, «@Nome», la stessa
     * forma che ha nel PDF. Lasciarla com'era vorrebbe dire un nome che si
     * tocca e risponde «non trovata».
     */
    private function ripuntaCitazioni(array $cantieri, array $mappa): void
    {
        if ($cantieri === []) {
            return;
        }

        $cambia = function (?string $testo) use ($mappa): ?string {
            if ($testo === null || ! str_contains($testo, '@[')) {
                return $testo;
            }

            return preg_replace_callback(Testo::CITAZIONE, function (array $m) use ($mappa) {
                if ($m[2] === 'contatto') {
                    return $m[0];
                }

                $nuovo = $mappa[$m[2]][(int) $m[3]] ?? null;

                return $nuovo === null ? "@{$m[1]}" : "@[{$m[1]}]({$m[2]}:{$nuovo})";
            }, $testo) ?? $testo;
        };

        $verbali = DB::table('verbali')->whereIn('cantiere_id', $cantieri)->select('id');
        $cose = DB::table('cose_da_fare')->whereIn('cantiere_id', $cantieri)->select('id');
        $note = DB::table('note_cantiere')->whereIn('cantiere_id', $cantieri)->select('id');

        foreach ([
            ['note_cantiere', ['testo'], fn ($q) => $q->whereIn('cantiere_id', $cantieri)],
            ['aggiornamenti_nota', ['testo'], fn ($q) => $q->whereIn('nota_cantiere_id', $note)],
            ['cose_da_fare', ['testo', 'descrizione'], fn ($q) => $q->whereIn('cantiere_id', $cantieri)],
            ['commenti_cosa_da_fare', ['testo'], fn ($q) => $q->whereIn('cosa_da_fare_id', $cose)],
            ['verbali', ['contenuto'], fn ($q) => $q->whereIn('cantiere_id', $cantieri)],
            ['punti_nota_verbale', ['testo'], fn ($q) => $q->whereIn('verbale_id', $verbali)],
        ] as [$tabella, $colonne, $filtro]) {
            $righe = $filtro(DB::table($tabella))
                ->where(fn ($q) => collect($colonne)->each(fn ($c) => $q->orWhere($c, 'like', '%@[%')))
                ->get(['id', ...$colonne]);

            foreach ($righe as $riga) {
                $nuovi = [];
                foreach ($colonne as $colonna) {
                    $nuovo = $cambia($riga->{$colonna});
                    if ($nuovo !== $riga->{$colonna}) {
                        $nuovi[$colonna] = $nuovo;
                    }
                }
                if ($nuovi !== []) {
                    DB::table($tabella)->where('id', $riga->id)->update($nuovi);
                }
            }
        }
    }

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
