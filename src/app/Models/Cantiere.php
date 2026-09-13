<?php

namespace App\Models;

use App\Models\Concerns\Archiviabile;
use App\Models\Concerns\BelongsToOrganization;
use App\Support\Moduli;
use App\Models\Concerns\BelongsToUsers;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Cantiere extends Model
{
    use HasFactory, Archiviabile, BelongsToOrganization, BelongsToUsers;

    /**
     * Capacità assegnabili agli utenti con cui il cantiere è condiviso.
     * Per ora solo la condivisione; l'elenco può crescere in futuro.
     */
    public const CAPABILITIES = ['condividi'];

    protected $table = 'cantieri';

    protected $fillable = [
        'nome',
        'codice',
        'indirizzo',
        'comune',
        'committente',
        'committente_email',
        'direttore_lavori_nome',
        'direttore_lavori_email',
        'csp_nome',
        'csp_email',
        'cse_nome',
        'cse_email',
        'descrizione',
        'data_inizio',
        'data_fine_presunta',
        'stato',
        'moduli',
        'gestione_economica',
        'token_pubblico',
    ];

    protected $casts = [
        'archiviato_il' => 'datetime',
        'data_inizio' => 'date',
        'data_fine_presunta' => 'date',
        // null = tutti i moduli disponibili; un elenco limita a quelli.
        'moduli' => 'array',
        'gestione_economica' => 'boolean',
    ];

    public function imprese(): BelongsToMany
    {
        return $this->belongsToMany(Impresa::class, 'cantiere_impresa')
            ->withPivot('ruolo', 'descrizione', 'colore', 'attivo')
            ->withTimestamps();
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
     * Dalla più recente, perché è quella che si vuole leggere per prima.
     */
    public function note(): HasMany
    {
        return $this->hasMany(NotaCantiere::class)->latest();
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

    public function verbali(): HasMany
    {
        return $this->hasMany(Verbale::class);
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
