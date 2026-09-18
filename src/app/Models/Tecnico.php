<?php

namespace App\Models;

use App\Models\Concerns\Archiviabile;
use App\Models\Concerns\HaContatti;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Un tecnico: progettista, strutturista, geologo, collaudatore, geometra delle
 * pratiche. Chi sul cantiere porta una firma invece di una squadra.
 *
 * ## L'anagrafica dello studio si riempie da sola
 *
 * **Ogni utente del gestionale è un tecnico**, e ce lo mette il programma: chi
 * apre questa pagina ci trova già i colleghi, senza doverli ribattere uno per
 * uno a partire da un elenco che il programma ha già. Vedi `perUtente()` e
 * l'aggancio su `User`.
 *
 * A mano si aggiungono gli **esterni** — il geologo, lo strutturista, il
 * collaudatore — che un accesso qui dentro non ce l'hanno e non devono averlo
 * per comparire in un cronoprogramma o per essere il CSE di un cantiere.
 *
 * ## Il nome
 *
 * Il nome sta sempre sulla scheda, anche per gli interni: la riga
 * dell'anagrafica dev'essere leggibile per conto suo — anche il giorno che
 * quell'utente viene eliminato — e le lavorazioni che porta il suo nome non
 * devono restare orfane. Finché nessuno lo corregge a mano, però, segue quello
 * dell'utente: vedi `seguivaIlNomeDi()`.
 *
 * ## Chi lo vede
 *
 * Tutta l'organizzazione, senza condivisione per utente: è l'elenco delle
 * persone dello studio e di chi ci lavora insieme, e nascondere un collega a un
 * collega non vorrebbe dire niente. È l'unica delle tre anagrafiche fatta così
 * — imprese e artigiani restano condivisibili una per una — ed è per questo che
 * qui non c'è il trait `BelongsToUsers`.
 *
 * Documenti non ne porta, a differenza delle altre due anagrafiche: la polizza
 * e l'iscrizione all'albo di un professionista non sono la stessa cosa del DURC
 * di un'impresa, e la spunta della sicurezza non li chiede. Il giorno che
 * servissero, il posto è `documentable`.
 */
class Tecnico extends Model
{
    use HasFactory, Archiviabile, HaContatti, BelongsToOrganization;

    protected $table = 'tecnici';

    protected $fillable = [
        'user_id',
        // «Ing.», «Arch.», «Geom.»: sta in un campo suo e non incollato al
        // nome, o l'elenco ordinato per cognome metterebbe tutti gli ingegneri
        // sotto la I.
        'titolo',
        'nome',
        'cognome',
        'ruolo',
        'studio',
        'albo',
        'partita_iva',
        'codice_fiscale',
        'indirizzo',
        'comune',
        'pec',
        'note',
        // Colore identificativo, usato dal modulo gantt per dipingere le
        // lavorazioni assegnate a questa anagrafica.
        'colore',
    ];

    protected $casts = [
        'archiviato_il' => 'datetime',
    ];

    /**
     * `nominativo` si chiama così anche sull'artigiano, e non è un caso: il
     * computo metrico e l'esportazione scrivono il nome dell'assegnatario
     * chiedendo `ragione_sociale ?? nominativo`, e un terzo nome per la stessa
     * cosa avrebbe voluto dire un terzo ramo in ognuno di quei posti.
     */
    protected $appends = ['nominativo', 'nominativo_esteso'];

    public function getNominativoAttribute(): string
    {
        return trim("{$this->cognome} {$this->nome}");
    }

    /**
     * Come lo si scrive su un documento: «Ing. Mario Rossi».
     *
     * L'altro — «Rossi Mario» — è quello con cui si cerca in un elenco, ed è
     * giusto che siano due: un verbale che intesta i lavori a «Rossi Mario»
     * sembra scritto da un computer, e un elenco ordinato per «Ing.» non serve
     * a nessuno.
     */
    public function getNominativoEstesoAttribute(): string
    {
        return trim(implode(' ', array_filter([$this->titolo, $this->nome, $this->cognome])));
    }

    /** L'utente del gestionale che è questa persona, se è uno di casa. */
    public function utente(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function isInterno(): bool
    {
        return $this->user_id !== null;
    }

    public function cantieri(): BelongsToMany
    {
        return $this->belongsToMany(Cantiere::class, 'cantiere_tecnico')
            ->withPivot('attivo', 'descrizione')
            ->withTimestamps();
    }

    /**
     * Che incarico ha su ognuno dei suoi cantieri.
     *
     * **Un tecnico non ha un incarico solo**: lo stesso professionista è
     * direttore lavori di una villa, CSE di un condominio e «strutture» su un
     * capannone. Il `ruolo` dell'anagrafica è quello abituale, quello con cui lo
     * si nomina in studio; questo dice cosa fa davvero, cantiere per cantiere.
     *
     * Una carica ufficiale vince sulla nota dell'associazione: «CSE» è una
     * nomina, «strutture» una descrizione, e chi legge vuole sapere prima la
     * nomina. Chiede le relazioni già caricate a chi lo chiama.
     *
     * @return list<array{cantiere_id: int, cantiere: string, incarico: string|null, attivo: bool}>
     */
    public function incarichi(): array
    {
        return $this->cantieri
            ->map(function (Cantiere $cantiere) {
                $cariche = $cantiere->figurePerTecnico()[$this->id] ?? [];

                return [
                    'cantiere_id' => $cantiere->id,
                    'cantiere' => $cantiere->nome,
                    'incarico' => $cariche !== []
                        ? implode(' e ', $cariche)
                        : ($cantiere->pivot->descrizione ?: null),
                    'attivo' => (bool) ($cantiere->pivot->attivo ?? true),
                ];
            })
            ->sortBy('cantiere')
            ->values()
            ->all();
    }

    // --- Visibilità --------------------------------------------------------

    /**
     * Li vede tutta l'organizzazione.
     *
     * La firma è la stessa di `BelongsToUsers::scopeVisibiliA` perché i
     * controller chiamano `visibiliA($utente)` senza sapere quale delle tre
     * anagrafiche hanno davanti. Qui l'utente non serve: a separare le
     * organizzazioni ci pensa già lo scope globale sul tenant.
     */
    public function scopeVisibiliA(Builder $query, User $user): Builder
    {
        return $query;
    }

    public function isVisibleTo(User $user): bool
    {
        return $this->organization_id === $user->organization_id || $user->isSuperadmin();
    }

    // --- I tecnici che sono utenti del gestionale --------------------------

    /**
     * Il tecnico che è questo utente, creandolo se non c'è ancora.
     *
     * È il punto da cui l'anagrafica si riempie da sola: lo chiama l'aggancio
     * su `User` a ogni nuovo accesso creato, e la migrazione che ha portato
     * dentro quelli che c'erano già.
     *
     * Non tocca un tecnico che esiste già — nemmeno per sistemargli il nome:
     * se qualcuno lo ha corretto a mano, quella correzione vale più di una
     * divisione automatica fatta su uno spazio.
     */
    public static function perUtente(User $utente): self
    {
        $esistente = self::withoutGlobalScopes()
            ->where('organization_id', $utente->organization_id)
            ->where('user_id', $utente->getKey())
            ->first();

        if ($esistente !== null) {
            return $esistente;
        }

        [$titolo, $nome, $cognome] = self::scomponiNome((string) $utente->name);

        $tecnico = new self([
            'user_id' => $utente->getKey(),
            'titolo' => $titolo,
            'nome' => $nome,
            'cognome' => $cognome,
        ]);

        // A mano e non dal trait: qui l'utente autenticato non c'entra — un
        // amministratore che crea un accesso per un collega sta creando il
        // tecnico *di quel collega*, nell'organizzazione di quel collega.
        $tecnico->organization_id = $utente->organization_id;
        $tecnico->save();

        // L'indirizzo con cui accede è il primo che il tecnico ha: da lì in poi
        // la scheda è sua, e se ne aggiungono altri non toccano l'accesso.
        if ($utente->email) {
            $tecnico->indirizziEmail()->create(['email' => $utente->email, 'ordine' => 0]);
        }

        return $tecnico;
    }

    /**
     * Se il nome sulla scheda è ancora quello che il programma aveva ricavato
     * da `$completo`, cioè se nessuno l'ha corretto a mano.
     *
     * Serve a decidere se seguire la rinomina di un utente: se il nome è stato
     * sistemato — «De Rossi» invece di «Rossi» — riscriverlo sarebbe rifare un
     * errore che qualcuno aveva già corretto.
     */
    public function seguivaIlNomeDi(string $completo): bool
    {
        [$titolo, $nome, $cognome] = self::scomponiNome($completo);

        return $this->titolo === $titolo && $this->nome === $nome && $this->cognome === $cognome;
    }

    /** I titoli che in cantiere precedono un nome, e che non sono il nome. */
    public const TITOLI = ['ing', 'arch', 'geom', 'dott', 'dr', 'prof', 'avv', 'p.i', 'perito', 'sig'];

    /**
     * Da «Ing. Mario Rossi» a titolo, nome e cognome.
     *
     * Da una parte c'è un campo solo — il nome di un utente, o quello che
     * qualcuno aveva scritto nella casella del direttore lavori — dall'altra
     * tre. La prima parola, se è un titolo, fa il titolo; poi la prima parola
     * che resta fa il nome e tutto il resto il cognome, che è la divisione
     * giusta quasi sempre.
     *
     * Quando non lo è si corregge dalla scheda, ed è anche il motivo per cui
     * quella correzione poi viene rispettata invece di essere riscritta.
     *
     * Con una parola sola diventa tutta cognome: «Rossi» è un cognome, e in un
     * elenco ordinato per cognome un nome finirebbe in un posto che non è il
     * suo.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public static function scomponiNome(string $completo): array
    {
        $parti = preg_split('/\s+/', trim($completo), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $titolo = '';

        if (count($parti) > 1) {
            $primo = mb_strtolower(rtrim($parti[0], '.'));

            if (in_array($primo, self::TITOLI, true)) {
                $titolo = array_shift($parti);
            }
        }

        if ($parti === []) {
            return [$titolo, '', ''];
        }

        if (count($parti) === 1) {
            return [$titolo, '', $parti[0]];
        }

        return [$titolo, array_shift($parti), implode(' ', $parti)];
    }
}
