<?php

namespace App\Models;

use App\Support\CantieriOspite;
use App\Models\Concerns\ApertoAgliOspiti;
use App\Models\Concerns\Archiviabile;
use App\Models\Concerns\BelongsToOrganization;
use App\Models\Concerns\HaAllegati;
use App\Support\Intestazione;
use App\Support\Moduli;
use App\Models\Concerns\BelongsToUsers;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Cantiere extends Model implements ApertoAgliOspiti
{
    /*
     * `HaAllegati` porta le foto caricate dalla linguetta Foto senza passare da
     * una nota o da un punto (modulo fotografie): sono del cantiere e basta.
     * Non c'entrano con `foto_path`, che è la miniatura dell'elenco.
     */
    use HasFactory, Archiviabile, BelongsToOrganization, BelongsToUsers, HaAllegati;

    /**
     * Da ospite passano i cantieri a cui si partecipa (vedi ApertoAgliOspiti),
     * purché lo studio titolare sia attivo: uno studio sospeso non entra nel
     * programma, e i suoi cantieri non restano aperti agli altri.
     */
    public static function righePerOspite(Builder $query, User $utente): void
    {
        $query->whereIn('cantieri.id', CantieriOspite::di($utente))
            ->whereIn('cantieri.organization_id', \Illuminate\Support\Facades\DB::table('organizations')->where('attiva', true)->select('id'));
    }

    /**
     * Capacità assegnabili agli utenti con cui il cantiere è condiviso.
     *
     * Vedere il cantiere non vuol dire poterne modificare tutto: il
     * coordinatore che lo segue per la sicurezza legge il programma lavori ma
     * non lo sposta, il direttore lavori fa il contrario. Le due aree hanno una
     * capacità ciascuna; quello che non appartiene a nessuna delle due — note,
     * cose da fare, imprese associate — resta di chiunque veda il cantiere.
     * Il proprietario e chi amministra le hanno sempre tutte.
     */
    public const CAPABILITIES = ['condividi', self::PIANIFICAZIONE, self::SICUREZZA];

    /** Modificare programmi lavori, lavorazioni e promemoria. */
    public const PIANIFICAZIONE = 'pianificazione';

    /** Caricare e togliere documenti, scrivere i sopralluoghi, sollecitare, pubblicare la pagina dei documenti. */
    public const SICUREZZA = 'sicurezza';

    protected $table = 'cantieri';

    protected $fillable = [
        'nome',
        'codice',
        'indirizzo',
        'comune',
        // Il punto sulla mappa: vedi la migrazione `posizione_dei_cantieri`.
        'latitudine',
        'longitudine',
        'committente',
        'committente_email',
        // Un'opera pubblica: porta con sé il RUP. Vedi `rup()`.
        'lavoro_pubblico',
        // Le figure del cantiere si scelgono dall'anagrafica dei tecnici:
        // vedi `direttoreLavori()` qui sotto per il perché non siano più due
        // caselle di testo.
        'direttore_lavori_tecnico_id',
        'csp_tecnico_id',
        'cse_tecnico_id',
        'rup_tecnico_id',
        'descrizione',
        'data_inizio',
        'data_fine_presunta',
        'stato',
        'moduli',
        'gestione_economica',
        'token_pubblico',
    ];

    /**
     * I nomi e le email delle tre figure, ricavati dall'anagrafica.
     *
     * Escono con i nomi di prima — `direttore_lavori_nome`, `cse_email` — e non
     * per pigrizia: li leggono così il PDF dei verbali, i segnaposto del testo
     * delle mail, l'esportazione del cantiere e la pagina pubblica, e tutti
     * vogliono la stessa cosa, cioè una riga da stampare. Cambiarne il nome in
     * quattro posti non avrebbe reso più chiaro niente.
     *
     * Il nome esce nella forma da documento — «Ing. Mario Rossi» e non «Rossi
     * Mario» — perché è così che finisce su un verbale.
     *
     * Sono di **sola lettura**: si scrivono scegliendo un altro tecnico, non
     * riscrivendo la stringa. È la differenza che prima non c'era, ed è la
     * ragione per cui lo stesso direttore lavori compariva scritto in tre modi
     * su tre cantieri.
     */
    protected $appends = [
        // Cambia quando cambia la foto: l'interfaccia lo mette nell'indirizzo, e
        // una foto nuova non resta nascosta dietro quella vecchia in cache.
        'foto_versione',
        // L'immagine dell'area per PSC e fascicolo, senza il percorso sul disco.
        'inquadramento_area',
        'direttore_lavori_nome',
        'direttore_lavori_email',
        'csp_nome',
        'csp_email',
        'cse_nome',
        'cse_email',
        'rup_nome',
        'rup_email',
    ];

    protected $casts = [
        'archiviato_il' => 'datetime',
        'data_inizio' => 'date',
        'data_fine_presunta' => 'date',
        // L'immagine dell'area di PSC e fascicolo: vedi InquadramentoArea.
        'inquadramento' => 'array',
        // null = tutti i moduli disponibili; un elenco limita a quelli.
        'moduli' => 'array',
        'gestione_economica' => 'boolean',
        // Vedi `intestazione()`.
        'intestazione_personale' => 'boolean',
        'lavoro_pubblico' => 'boolean',
        // Numeri, non le stringhe che il tipo decimal darebbe: chi le legge
        // ci fa dei conti.
        'latitudine' => 'float',
        'longitudine' => 'float',
    ];

    /**
     * Le tre figure del cantiere, in ordine di comparsa sui documenti.
     *
     * La chiave è il nome della relazione, il valore l'etichetta con cui la
     * figura si chiama a voce e sui verbali. Chi deve ciclarle — l'interfaccia,
     * l'associazione automatica, l'esportazione — parte da qui invece di
     * ripetere tre volte lo stesso elenco in tre posti diversi.
     */
    public const FIGURE = [
        'direttoreLavori' => 'direttore lavori',
        'csp' => 'CSP',
        'cse' => 'CSE',
        // Solo nei lavori pubblici: altrove la colonna resta vuota (la svuota
        // il controller), e chi scorre le figure non trova niente.
        'rup' => 'RUP',
    ];

    /**
     * Chi dirige i lavori.
     *
     * Era una casella di testo con accanto l'email, ed era comodo finché il
     * direttore lavori restava un nome da stampare su un verbale. Adesso è una
     * **persona dell'anagrafica**: la stessa che può avere in carico una
     * pratica nel cronoprogramma, che compare fra chi lavora sul cantiere e che
     * si scrive una volta sola invece di essere ribattuta — con una lettera di
     * differenza — su ogni commessa che segue.
     */
    public function direttoreLavori(): BelongsTo
    {
        return $this->belongsTo(Tecnico::class, 'direttore_lavori_tecnico_id');
    }

    /** Il coordinatore per la progettazione. */
    public function csp(): BelongsTo
    {
        return $this->belongsTo(Tecnico::class, 'csp_tecnico_id');
    }

    /** Il coordinatore per l'esecuzione: spesso, ma non sempre, lo stesso del CSP. */
    public function cse(): BelongsTo
    {
        return $this->belongsTo(Tecnico::class, 'cse_tecnico_id');
    }

    /**
     * Il responsabile unico del progetto, nei lavori pubblici.
     *
     * Per il D.Lgs. 81/2008 è anche il responsabile dei lavori (art. 89 c. 1
     * lett. c): per questo il PSC e il fascicolo lo mettono in quella riga
     * quando non ne è scritto un altro.
     */
    public function rup(): BelongsTo
    {
        return $this->belongsTo(Tecnico::class, 'rup_tecnico_id');
    }

    /** Come si chiama dove compare una riga sola. Vedi `Impresa::etichetta()`. */
    public function etichetta(): string
    {
        return $this->nome;
    }

    /**
     * Come si chiama il cantiere nei documenti ufficiali (piani di sicurezza,
     * verbali, cronoprogramma): l'indirizzo, se c'è. Il nome è un'etichetta
     * amichevole per ritrovarlo fra i tanti del portale, e fuori di qui non
     * dice niente a nessuno.
     */
    /**
     * Chi si presenta in testa ai documenti del cantiere: lo studio, o il
     * proprietario quando il cantiere è segnato come personale.
     *
     * È il posto **unico** della scelta: cronoprogramma stampato, mail di
     * verbali, solleciti e promemoria, scheda esportata lo chiedono qui. La
     * persona è il proprietario e non chi preme «stampa»: un verbale scritto
     * da un collaboratore su un incarico dell'ing. Rossi è dell'ing. Rossi.
     * Passata la proprietà, passa l'intestazione — il cantiere è dell'altro.
     *
     * Un cantiere personale rimasto senza proprietario (l'accesso è stato
     * eliminato) torna allo studio: è comunque dello studio che lo conserva,
     * e un'intestazione vuota non direbbe di chi è il documento.
     */
    public function intestazione(): Intestazione
    {
        if ($this->intestazione_personale && ($proprietario = $this->proprietario()) !== null) {
            return $proprietario->intestazionePersonale();
        }

        // `organization` e non lo studio di chi guarda: il superadmin che
        // stampa il cantiere di un altro studio deve vederlo come lo vedono loro.
        return $this->organization?->intestazione()
            ?? new Intestazione(nome: null, sottotitolo: null, sitoWeb: null, logo: null);
    }

    /** Il proprietario del cantiere, se ne ha ancora uno. */
    public function proprietario(): ?User
    {
        return $this->utenti()->wherePivot('role', 'owner')->first();
    }

    public function denominazione(): string
    {
        $dove = collect([$this->indirizzo, $this->comune])->map(fn ($v) => trim((string) $v))->filter()->implode(', ');

        return $dove !== '' ? $dove : (string) $this->nome;
    }

    public function imprese(): BelongsToMany
    {
        return $this->belongsToMany(Impresa::class, 'cantiere_impresa')
            ->withPivot('ruolo', 'descrizione', 'colore', 'attivo')
            ->withTimestamps();
    }

    /**
     * Le imprese che il programma dei lavori prevede e che non sono ancora
     * state scelte: vedi `ImpresaDaDefinire`. In ordine di nome, come le vere.
     */
    public function impreseDaDefinire(): HasMany
    {
        return $this->hasMany(ImpresaDaDefinire::class)->orderBy('nome');
    }

    public function artigiani(): BelongsToMany
    {
        return $this->belongsToMany(Artigiano::class, 'cantiere_artigiano')
            ->withPivot('descrizione', 'colore', 'attivo')
            ->withTimestamps();
    }

    /**
     * I tecnici incaricati: progettista, strutture, pratiche, collaudo.
     *
     * Stessa forma delle altre due associazioni perché fanno lo stesso lavoro
     * — dicono chi c'è su questo cantiere, con che incarico e di che colore —
     * e perché il diagramma di Gantt le tratta allo stesso modo.
     */
    public function tecnici(): BelongsToMany
    {
        return $this->belongsToMany(Tecnico::class, 'cantiere_tecnico')
            ->withPivot('descrizione', 'colore', 'attivo')
            ->withTimestamps();
    }

    // --- Moduli usati da questo cantiere -----------------------------------

    /**
     * Quali moduli si usano su questo cantiere.
     *
     * Non è una concessione come quelle dell'organizzazione e dell'utente — che
     * dicono chi *ha diritto* a cosa — ma una scelta d'uso: su questo cantiere
     * seguo i documenti ma non la pianificazione.
     *
     * `null` vale «tutti»: è il valore dei cantieri creati prima che la scelta
     * esistesse, e il predefinito dei nuovi. Chi non ha mai aperto quel riquadro
     * non deve trovarsi qualcosa di spento.
     *
     * @return list<string>
     */
    /**
     * Il percorso della foto sul disco non esce mai: la foto si chiede alla sua
     * rotta, che controlla chi la chiede.
     */
    protected $hidden = ['foto_path', 'inquadramento'];

    /** Null se il cantiere non ha una foto; altrimenti un'impronta del file. */
    public function getFotoVersioneAttribute(): ?string
    {
        return $this->foto_path ? substr(md5($this->foto_path), 0, 12) : null;
    }

    /**
     * L'immagine dell'area come la vede l'interfaccia: didascalia, nome del
     * file e una versione da mettere nell'indirizzo, come per la foto. Il
     * percorso resta dentro: l'immagine si chiede alla sua rotta.
     *
     * @return array{didascalia: ?string, nome: ?string, versione: string}|null
     */
    public function getInquadramentoAreaAttribute(): ?array
    {
        $i = $this->inquadramento;

        return empty($i['percorso']) ? null : [
            'didascalia' => $i['didascalia'] ?? null,
            'nome' => $i['nome'] ?? null,
            'versione' => substr(md5($i['percorso']), 0, 12),
        ];
    }

    public function getDirettoreLavoriNomeAttribute(): ?string
    {
        return $this->direttoreLavori?->nominativo_esteso;
    }

    public function getDirettoreLavoriEmailAttribute(): ?string
    {
        return $this->direttoreLavori?->emailPrincipale();
    }

    public function getCspNomeAttribute(): ?string
    {
        return $this->csp?->nominativo_esteso;
    }

    public function getCspEmailAttribute(): ?string
    {
        return $this->csp?->emailPrincipale();
    }

    public function getCseNomeAttribute(): ?string
    {
        return $this->cse?->nominativo_esteso;
    }

    public function getCseEmailAttribute(): ?string
    {
        return $this->cse?->emailPrincipale();
    }

    public function getRupNomeAttribute(): ?string
    {
        return $this->rup?->nominativo_esteso;
    }

    public function getRupEmailAttribute(): ?string
    {
        return $this->rup?->emailPrincipale();
    }

    /**
     * Chi ricopre una figura su questo cantiere, per etichetta.
     *
     * Serve a chi deve dire «questo è il CSE» partendo dal tecnico invece che
     * dalla figura: l'elenco di chi lavora sul cantiere scorre le persone, non
     * i ruoli.
     *
     * @return array<int, list<string>> id del tecnico => etichette che ricopre
     */
    public function figurePerTecnico(): array
    {
        $mappa = [];

        foreach (self::FIGURE as $relazione => $etichetta) {
            $id = $this->getAttribute(self::colonnaFigura($relazione));

            if ($id !== null) {
                $mappa[(int) $id][] = $etichetta;
            }
        }

        return $mappa;
    }

    /**
     * Se questa persona può modificare un'area del cantiere — vedi
     * `CAPABILITIES`. È lo stesso controllo della condivisione: la sola
     * lettura non concede niente, proprietario e amministratori tutto.
     */
    public function puoModificare(User $utente, string $area): bool
    {
        return $this->userCan($utente, $area);
    }

    /**
     * Le capacità da proporre a chi riceve il cantiere, lette dalla figura che
     * ricopre: al CSP e al CSE la sicurezza, al direttore lavori la
     * pianificazione. Chi non è una figura del cantiere le riceve tutte e due,
     * come succedeva prima che esistessero: il proprietario le toglie se vuole.
     *
     * @return list<string>
     */
    public function capacitaSuggerite(User $utente): array
    {
        $suggerite = [];

        if ($this->coordinatoDa($utente)) {
            $suggerite[] = self::SICUREZZA;
        }

        if ($this->direttoDa($utente)) {
            $suggerite[] = self::PIANIFICAZIONE;
        }

        return $suggerite === [] ? [self::PIANIFICAZIONE, self::SICUREZZA] : $suggerite;
    }

    /**
     * Chi risponde della sicurezza di questo cantiere: il CSP e il CSE.
     *
     * Le scadenze dei documenti sono il loro lavoro e di nessun altro — il
     * direttore lavori vede lo stesso cantiere ma quei documenti non tocca a lui
     * sistemarli. Sta qui, sul cantiere, perché la domanda se la fanno la
     * dashboard personale e la pagina delle scadenze, e due risposte diverse
     * alla stessa domanda sarebbero peggio di nessuna risposta.
     *
     * Il legame passa dall'anagrafica: la figura di un cantiere è un tecnico, e
     * una persona è il tecnico che porta il suo accesso.
     */
    public function coordinatoDa(User $utente): bool
    {
        return in_array($utente->id, [$this->csp?->user_id, $this->cse?->user_id], true);
    }

    /**
     * Chi dirige i lavori di questo cantiere: lo stesso legame di
     * `coordinatoDa`, attraverso il tecnico che porta il suo accesso.
     */
    public function direttoDa(User $utente): bool
    {
        $tecnico = $this->direttoreLavori?->user_id;

        return $tecnico !== null && $tecnico === $utente->id;
    }

    /** Gli stessi cantieri, quando la domanda si fa a una query. */
    public function scopeCoordinatiDa(Builder $query, User $utente): Builder
    {
        $tecnici = Tecnico::query()->where('user_id', $utente->id)->pluck('id')->all();

        if ($tecnici === []) {
            // Chi non ha una scheda fra i tecnici non coordina niente: senza
            // questo, `whereIn` con un elenco vuoto non filtrerebbe nulla.
            return $query->whereRaw('1 = 0');
        }

        return $query->where(fn ($q) => $q
            ->whereIn('csp_tecnico_id', $tecnici)
            ->orWhereIn('cse_tecnico_id', $tecnici));
    }

    /** La colonna che tiene una figura: `direttoreLavori` => `direttore_lavori_tecnico_id`. */
    public static function colonnaFigura(string $relazione): string
    {
        return match ($relazione) {
            'direttoreLavori' => 'direttore_lavori_tecnico_id',
            'csp' => 'csp_tecnico_id',
            'cse' => 'cse_tecnico_id',
            'rup' => 'rup_tecnico_id',
        };
    }

    /**
     * Chi è una figura del cantiere ci lavora, e quindi ci sta dentro.
     *
     * Sceglierlo dai dati del cantiere lo associa: senza, il direttore lavori
     * sarebbe una scritta in cima alla scheda e poi non comparirebbe fra chi ci
     * lavora né nel menu delle assegnazioni, e toccherebbe aggiungerlo una
     * seconda volta a mano — cioè ricordarsi di dire due volte la stessa cosa.
     *
     * L'associazione **non si toglie** quando la figura cambia. Un direttore
     * lavori sostituito a metà opera ci ha comunque lavorato, e le lavorazioni
     * che gli sono assegnate e i verbali che lo nominano restano: chi vuole
     * levarlo di mezzo lo fa dall'elenco, che è il posto dove si vede cosa si
     * sta togliendo.
     */
    protected static function booted(): void
    {
        static::saved(function (self $cantiere): void {
            $colonne = array_map(self::colonnaFigura(...), array_keys(self::FIGURE));

            if (! $cantiere->wasRecentlyCreated && ! $cantiere->wasChanged($colonne)) {
                return;
            }

            foreach (self::FIGURE as $relazione => $etichetta) {
                $id = $cantiere->getAttribute(self::colonnaFigura($relazione));

                if ($id === null) {
                    continue;
                }

                // Solo se non c'è già, e non `syncWithoutDetaching`: quello
                // riscrive il pivot di chi c'è. Se quel tecnico era stato
                // associato con un incarico suo — «strutture» — quella
                // descrizione resta, e la figura ufficiale si legge comunque
                // dalla scheda del cantiere.
                if (! $cantiere->tecnici()->whereKey($id)->exists()) {
                    $cantiere->tecnici()->attach($id, ['descrizione' => $etichetta]);
                }
            }
        });
    }

    public function moduliUsati(): array
    {
        $scelti = $this->moduli;

        if (! is_array($scelti)) {
            return array_keys(Moduli::assegnabili());
        }

        return array_values(array_intersect(array_keys(Moduli::assegnabili()), $scelti));
    }

    /**
     * Se un modulo è in uso su questo cantiere.
     *
     * I moduli core sono sempre attivi: sono l'anagrafica, e senza di loro il
     * cantiere non esisterebbe.
     */
    public function usaModulo(string $chiave): bool
    {
        return Moduli::isCore($chiave) || in_array($chiave, $this->moduliUsati(), true);
    }

    /**
     * Se le pagine pubbliche di questo modulo possono rispondere.
     *
     * Il link pubblico (checklist della sicurezza, diagramma, calendario) vale
     * finché vale il cantiere a cui appartiene. Prima restava acceso sempre:
     * con lo studio sospeso, con il cantiere archiviato, con il modulo tolto
     * allo studio o spento sul cantiere. Erano tutti modi di dire «questo non
     * si usa più» che il link ignorava.
     *
     * Il token non si tocca: riattivando lo studio, ripristinando il cantiere
     * o riaccendendo il modulo, lo stesso indirizzo torna a funzionare, e chi
     * l'aveva ricevuto non deve farselo rimandare.
     */
    public function pubblicabile(string $modulo): bool
    {
        $studio = $this->organization;

        return ! $this->isArchiviato()
            && $studio !== null
            && $studio->attiva
            && $studio->haModulo($modulo)
            && $this->usaModulo($modulo);
    }

    /**
     * Se su questo cantiere si parla di soldi.
     *
     * Spenta, spariscono i preventivi a forfait e gli importi delle
     * lavorazioni: non tutti i cantieri passano dallo stesso ufficio, e un
     * totale in euro mostrato a chi non gli compete è rumore nel migliore dei
     * casi. I dati restano dove sono — si riaccende e si ritrova tutto.
     *
     * Il valore nullo vale «accesa»: è quello dei cantieri creati prima che la
     * scelta esistesse.
     */
    public function usaGestioneEconomica(): bool
    {
        return $this->gestione_economica !== false;
    }

    /**
     * Colore con cui disegnare le lavorazioni di ogni assegnatario su questo
     * cantiere, indicizzato per «tipo:id».
     *
     * Il colore scelto sul cantiere vince su quello dell'anagrafica: la
     * leggibilità di un diagramma dipende dai colori che ci stanno accanto, e
     * quelli cambiano da cantiere a cantiere.
     *
     * @return array<string, string>
     */
    public function coloriAssegnatari(): array
    {
        $mappa = [];

        foreach ($this->imprese as $impresa) {
            $mappa["impresa:{$impresa->id}"] = $impresa->pivot->colore ?: $impresa->colore;
        }

        foreach ($this->artigiani as $artigiano) {
            $mappa["artigiano:{$artigiano->id}"] = $artigiano->pivot->colore ?: $artigiano->colore;
        }

        foreach ($this->tecnici as $tecnico) {
            $mappa["tecnico:{$tecnico->id}"] = $tecnico->pivot->colore ?: $tecnico->colore;
        }

        return $mappa;
    }

    /**
     * Le note libere: il taccuino della commessa, fuori da ogni modulo.
     *
     * Dalla più recente, perché è quella che si vuole leggere per prima: per
     * data del fatto, e a parità di giorno per ordine di scrittura.
     */
    public function note(): HasMany
    {
        return $this->hasMany(NotaCantiere::class)->orderByDesc('data')->latest()->orderByDesc('id');
    }

    /**
     * Il fascicolo amministrativo: le pratiche edilizie del cantiere.
     *
     * In ordine di data crescente, al contrario delle note. Le pratiche sono
     * una catena — la variante si appoggia al titolo iniziale, la fine lavori a
     * quello che l'ha preceduta — e si leggono nell'ordine in cui sono
     * successe, come il fascicolo che si consegna in Comune. Sono anche poche:
     * mettere in cima la più recente non farebbe risparmiare nessuno scorrimento.
     */
    public function praticheEdilizie(): HasMany
    {
        return $this->hasMany(PraticaEdilizia::class)->orderBy('data')->orderBy('id');
    }

    /**
     * I contatti utili: chi c'entra col cantiere senza lavorarci.
     *
     * In ordine di inserimento e non alfabetico: una rubrica di cantiere si
     * scrive man mano che le persone saltano fuori, e chi la rilegge ritrova le
     * prime righe dove le aveva lasciate.
     */
    public function contattiUtili(): HasMany
    {
        return $this->hasMany(ContattoCantiere::class)->orderBy('id');
    }

    /**
     * I preventivi a forfait: le cifre pattuite con le imprese e gli artigiani.
     *
     * Dalla più recente, come le note: su un cantiere in corso l'ultimo accordo
     * preso è quello di cui si sta ancora parlando. Chi non ha una data finisce
     * in coda — non è ancora datato, non è ancora successo.
     */
    public function preventivi(): HasMany
    {
        return $this->hasMany(Preventivo::class)
            ->orderByRaw('data is null')
            ->orderByDesc('data')
            ->orderByDesc('id');
    }

    /**
     * Quanto valgono i lavori di questo cantiere.
     *
     * Le due strade per dare un prezzo si sommano senza sovrapporsi, ed è
     * l'unico modo di sommarle senza contare due volte gli stessi soldi:
     *
     * - i **forfait** valgono per intero, quale che sia il numero di lavorazioni
     *   che vi si appoggiano — la cifra è pattuita, non si ricalcola;
     * - le lavorazioni **fuori dai forfait** valgono il proprio importo.
     *
     * Le lavorazioni comprese in un forfait sono escluse per costruzione: una
     * di loro un importo suo non può averlo (vedi il `saving` su Lavorazione),
     * quindi la somma degli importi non le tocca mai.
     *
     * Il conto attraversa **tutti i diagrammi** del cantiere. Un cantiere con
     * due diagrammi che descrivono lo stesso lavoro in due modi conterebbe le
     * sue lavorazioni due volte, e per questo l'interfaccia dice sempre da dove
     * viene il numero invece di mostrarlo e basta.
     *
     * `senza_importo` non è un dettaglio da nascondere: un totale che ignora in
     * silenzio le lavorazioni ancora senza prezzo sembra completo e non lo è.
     *
     * @return array<string, float|int>
     */
    public function importiLavori(): array
    {
        $forfait = (float) $this->preventivi()->sum('importo');

        $lavorazioni = Lavorazione::query()
            ->whereIn('gantt_id', $this->gantt()->select('id'));

        $aMisura = (float) (clone $lavorazioni)->whereNull('preventivo_id')->sum('importo');

        return [
            'forfait' => $forfait,
            'a_misura' => $aMisura,
            'totale' => $forfait + $aMisura,
            'preventivi' => (int) $this->preventivi()->count(),
            'lavorazioni_a_forfait' => (int) (clone $lavorazioni)->whereNotNull('preventivo_id')->count(),
            'lavorazioni_senza_importo' => (int) (clone $lavorazioni)
                ->whereNull('preventivo_id')
                ->whereNull('importo')
                ->count(),
        ];
    }

    /**
     * Le cose da fare: il promemoria pratico del cantiere, con la spunta.
     *
     * Prima quelle aperte, poi le chiuse dalla più recente — è l'ordine in cui
     * si guarda una lista del genere: cosa manca, e cosa è stato fatto ultimamente.
     */
    public function coseDaFare(): HasMany
    {
        return $this->hasMany(CosaDaFare::class)
            ->orderByRaw('fatto_il is null desc')
            ->orderByDesc('fatto_il')
            ->orderBy('id');
    }

    /** Gli inviti in attesa per le persone di un altro studio: vedi InvitoCantiere. */
    public function inviti(): HasMany
    {
        return $this->hasMany(InvitoCantiere::class);
    }

    public function verbali(): HasMany
    {
        return $this->hasMany(Verbale::class);
    }

    /** Il PSC e il fascicolo dell'opera (modulo psc): al più uno per specie. */
    public function pianiSicurezza(): HasMany
    {
        return $this->hasMany(PianoSicurezza::class);
    }

    /**
     * Le verifiche ricorrenti della sicurezza, nell'ordine in cui il CSE le
     * ritrova nel verbale di sopralluogo.
     */
    public function verificheRicorrenti(): HasMany
    {
        return $this->hasMany(VerificaCantiere::class)->orderBy('ordine')->orderBy('id');
    }

    /**
     * Diagrammi di Gantt del cantiere (modulo pianificazione).
     *
     * La relazione vive qui, sull'anagrafica condivisa, perché il cantiere è lo
     * stesso oggetto per tutti i moduli: è il modulo a dipendere dal cantiere,
     * non il contrario. A modulo spento la relazione semplicemente non viene
     * mai percorsa.
     */
    public function gantt(): HasMany
    {
        return $this->hasMany(Gantt::class);
    }

    /**
     * Le tavole del cantiere (modulo disegni).
     *
     * Dal più recente: su un cantiere in corso l'ultima tavola caricata è quasi
     * sempre quella che si sta cercando, perché è la revisione buona.
     */
    public function disegni(): HasMany
    {
        return $this->hasMany(Disegno::class)->latest();
    }

    /**
     * Documenti propri del cantiere (non quelli di imprese/artigiani).
     */
    public function documenti(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }

    /**
     * Tutti i documenti che fanno riferimento a questo cantiere (anche di imprese/artigiani).
     */
    public function tuttiIDocumenti(): HasMany
    {
        return $this->hasMany(Document::class, 'cantiere_id');
    }

}
