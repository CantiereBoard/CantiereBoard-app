<?php

namespace App\Models;

use App\Models\Concerns\HaAllegati;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Una cosa da fare su un cantiere.
 *
 * Si spunta e si despunta: chiudere per sbaglio una voce e non poterla
 * riaprire costringerebbe a riscriverla, perdendo chi l'aveva scritta e
 * quando.
 */
class CosaDaFare extends Model
{
    use HaAllegati, HasFactory;

    /**
     * I commenti se ne vanno con la foreign key, cioè senza passare dal
     * modello: le loro foto vanno tolte prima, o resterebbero sul disco con
     * una riga che non indica più niente.
     */
    protected static function booted(): void
    {
        static::deleting(function (CosaDaFare $cosa): void {
            foreach ($cosa->commenti()->get() as $commento) {
                $commento->eliminaAllegati();
            }
        });
    }

    /**
     * L'inflector inglese da "CosaDaFare" ricaverebbe `cosa_da_fares`. Come
     * per note, mansioni e canali, il nome italiano va dichiarato.
     */
    protected $table = 'cose_da_fare';

    /**
     * Dove si fa una cosa. Finiscono nel database: non vanno cambiati.
     *
     * Sono due elenchi e non un'etichetta su uno solo perché non si guardano
     * nello stesso momento: quello di cantiere col telefono in mano sul posto,
     * quello di studio alla scrivania.
     */
    public const CANTIERE = 'cantiere';

    public const STUDIO = 'studio';

    /**
     * Quanto conta, e solo per le voci di studio.
     *
     * Tre livelli e non cinque: con cinque nessuno usa quelli di mezzo, e gli
     * ultimi due diventano sinonimi da discutere ogni volta. Tre si scelgono
     * senza pensarci e restano confrontabili fra persone diverse.
     */
    public const ALTA = 'alta';

    public const MEDIA = 'media';

    public const BASSA = 'bassa';

    /**
     * Dalla più importante alla meno: l'ordine in cui si guardano, non quello
     * alfabetico che metterebbe «alta» accanto a «bassa».
     */
    public const PRIORITA = [self::ALTA, self::MEDIA, self::BASSA];

    /**
     * Quella di chi non sceglie.
     *
     * Non «alta»: se il valore di partenza fosse il più urgente, la dashboard —
     * che mostra solo le alte — si riempirebbe di voci che nessuno ha mai
     * giudicato urgenti, e smetterebbe di dire qualcosa.
     */
    public const PRIORITA_PREDEFINITA = self::MEDIA;

    protected $fillable = ['cantiere_id', 'ambito', 'priorita', 'in_corso_dal', 'in_attesa_dal', 'nascosta_fino_al', 'user_id', 'assegnato_a', 'testo', 'descrizione', 'fatto_il', 'fatto_da'];

    protected $casts = [
        'fatto_il' => 'datetime',
        'in_corso_dal' => 'datetime',
        'in_attesa_dal' => 'datetime',
        // Con il formato: una data serializzata a mezzanotte di Roma e
        // convertita in UTC tornerebbe indietro di un giorno, e una voce
        // nascosta «fino a lunedì» ricomparirebbe la domenica.
        'nascosta_fino_al' => 'date:Y-m-d',
    ];

    public function cantiere(): BelongsTo
    {
        return $this->belongsTo(Cantiere::class);
    }

    /** Chi l'ha scritta. Null se quell'utente è stato eliminato. */
    public function autore(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Chi l'ha spuntata. */
    public function esecutore(): BelongsTo
    {
        return $this->belongsTo(User::class, 'fatto_da');
    }

    /**
     * Chi deve farla. Facoltativo: molte voci nascono per non essere
     * dimenticate, e chi le farà si decide dopo.
     */
    public function incaricato(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assegnato_a');
    }

    /**
     * I commenti, dal più vecchio: una cosa da fare si segue nel tempo, e la
     * storia si legge nell'ordine in cui è successa.
     */
    public function commenti(): HasMany
    {
        return $this->hasMany(CommentoCosaDaFare::class)->orderBy('created_at')->orderBy('id');
    }

    /**
     * Le etichette: che genere di lavoro è — telefonata, mail, disegno.
     *
     * Solo le voci di studio le portano. In cantiere conta dove sta il
     * problema, e la voce lo dice già da sé; alla scrivania conta invece
     * quanto costa farla, ed è quello che l'etichetta dice a colpo d'occhio.
     */
    public function etichette(): BelongsToMany
    {
        return $this->belongsToMany(
            EtichettaDaFare::class,
            'etichette_cose_da_fare',
            'cosa_da_fare_id',
            'etichetta_da_fare_id',
        )->orderBy('nome');
    }

    /**
     * Le voci di studio con priorità alta: quelle che la dashboard mostra.
     *
     * Il confronto è sulla stringa e non sul posto nell'elenco `PRIORITA`
     * perché è così che sta scritto nel database, e una riga vecchia con la
     * colonna a nulla — se mai ne restasse una — non è alta.
     */
    public function scopeUrgenti(Builder $query): Builder
    {
        return $query->where('ambito', self::STUDIO)->where('priorita', self::ALTA);
    }

    /**
     * Quanto conta, come numero: 0 è la più urgente.
     *
     * Serve a ordinare — in SQL l'ordine alfabetico metterebbe «alta» e
     * «bassa» vicine — e a una voce di cantiere, che priorità non ne ha,
     * risponde con l'ultimo posto invece che con un errore.
     */
    public function pesoPriorita(): int
    {
        $posto = array_search($this->priorita, self::PRIORITA, true);

        return $posto === false ? count(self::PRIORITA) : $posto;
    }

    /**
     * Quelle che toccano a questa persona: assegnate a lei, o scritte da lei e
     * non ancora assegnate a nessuno. Una voce senza incaricato resta di chi
     * l'ha scritta finché non la passa a un altro: è lui che sa perché esiste.
     */
    public function scopeDiCompetenzaDi(Builder $query, User $utente): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where('assegnato_a', $utente->id)
            ->orWhere(fn (Builder $q) => $q->whereNull('assegnato_a')->where('user_id', $utente->id)));
    }

    public function scopeDaFare(Builder $query): Builder
    {
        return $query->whereNull('fatto_il');
    }

    // --- Messe da parte senza essere fatte ---------------------------------

    /**
     * Quelle che adesso si devono vedere: le non nascoste, e quelle la cui
     * data è arrivata.
     *
     * Il confronto con oggi basta e non serve nessun lavoro pianificato che le
     * risvegli: una voce nascosta «fino al 10» il giorno 10 è di nuovo qui, e
     * **nello stato esatto in cui era** — nessuna colonna è stata toccata nel
     * frattempo.
     */
    public function scopeVisibili(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereNull('nascosta_fino_al')
            ->orWhere('nascosta_fino_al', '<=', now()->toDateString()));
    }

    /** Quelle rinviate a una data che non è ancora arrivata. */
    public function scopeNascoste(Builder $query): Builder
    {
        return $query->whereNotNull('nascosta_fino_al')
            ->where('nascosta_fino_al', '>', now()->toDateString());
    }

    /** Quelle che aspettano una risposta da qualcun altro. */
    public function scopeInAttesa(Builder $query): Builder
    {
        return $query->whereNotNull('in_attesa_dal');
    }

    /** Quelle che qualcuno ha preso in mano e non ha ancora finito. */
    public function scopeInCorso(Builder $query): Builder
    {
        return $query->whereNotNull('in_corso_dal');
    }

    public function isInCorso(): bool
    {
        return $this->in_corso_dal !== null;
    }

    // --- Le colonne del kanban ---------------------------------------------

    /**
     * Le colonne del kanban dello studio, nell'ordine in cui si leggono.
     * Finiscono nelle richieste dell'interfaccia: non vanno cambiate.
     */
    public const COLONNE = ['da_fare', 'in_corso', 'in_attesa', 'fatta'];

    /**
     * In quale colonna sta questa voce.
     *
     * Le colonne di stato si sovrappongono — una voce in corso può mettersi ad
     * aspettare un riscontro — e vince quella più avanti: fatta su tutto, poi
     * l'attesa, perché una voce che aspetta qualcun altro non si sta facendo.
     */
    public function colonna(): string
    {
        return match (true) {
            $this->isFatta() => 'fatta',
            $this->isInAttesa() => 'in_attesa',
            $this->isInCorso() => 'in_corso',
            default => 'da_fare',
        };
    }

    /**
     * Porta la voce in una colonna: un'unica mossa che lascia acceso solo lo
     * stato di quella colonna.
     *
     * Le date si riscrivono solo quando lo stato cambia davvero: rimettere in
     * «in corso» una voce che già lo era non deve azzerare da quando lo è.
     */
    public function spostaIn(string $colonna, User $utente): void
    {
        $adesso = now();

        $this->in_corso_dal = $colonna === 'in_corso' ? ($this->in_corso_dal ?? $adesso) : null;
        $this->in_attesa_dal = $colonna === 'in_attesa' ? ($this->in_attesa_dal ?? $adesso) : null;

        if ($colonna === 'fatta') {
            if (! $this->isFatta()) {
                $this->fatto_il = $adesso;
                $this->fatto_da = $utente->id;
            }
        } else {
            $this->fatto_il = null;
            $this->fatto_da = null;
        }

        $this->save();
    }

    public function isInAttesa(): bool
    {
        return $this->in_attesa_dal !== null;
    }

    /**
     * Se adesso è nascosta. Il giorno scelto è quello in cui **torna**: chi
     * scrive «fino al 10» il 10 se la ritrova davanti.
     */
    public function isNascosta(): bool
    {
        return $this->nascosta_fino_al !== null
            && $this->nascosta_fino_al->toDateString() > now()->toDateString();
    }

    public function scopeFatte(Builder $query): Builder
    {
        return $query->whereNotNull('fatto_il');
    }

    public function isFatta(): bool
    {
        return $this->fatto_il !== null;
    }
}
