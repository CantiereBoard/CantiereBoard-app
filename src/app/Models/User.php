<?php

namespace App\Models;

use App\Enums\Ruolo;
use App\Mail\AccessoUtente;
use App\Support\Intestazione;
use App\Support\Moduli;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'organization_id',
        'name',
        'email',
        'password',
        'role',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        // Ha la sua rotta (`profilo/intestazione`), che lo restituisce con il
        // logo già pronto da mostrare invece del percorso sul disco.
        'profilo_personale',
        // Il seme e i codici di riserva della verifica in due passaggi non
        // escono mai da qui: un toArray() dimenticato in una risposta li
        // consegnerebbe a chiunque la legga.
        'due_fattori_segreto',
        'due_fattori_riserva',
        'due_fattori_ultimo_passo',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'due_fattori_segreto' => 'encrypted',
        'due_fattori_attivo_dal' => 'datetime',
        'due_fattori_ultimo_passo' => 'integer',
        'role' => Ruolo::class,
        'preferenze' => 'array',
        // Come si presenta quando un cantiere è suo e non dello studio: vedi
        // `profiloPersonale()`.
        'profilo_personale' => 'array',
        'deve_cambiare_password' => 'boolean',
        // In byte; null vuol dire nessun limite oltre a quello dello studio.
        'quota_spazio' => 'integer',
        // L'ultima volta che si è fatto vivo, non l'ultimo accesso: lo aggiorna
        // il middleware RegistraAttivita a ogni richiesta, letture comprese.
        'ultima_attivita_il' => 'datetime',
    ];

    /**
     * Esposto nelle risposte JSON perché il frontend e le viste di
     * condivisione ragionano ancora in termini di "è un amministratore?".
     */
    protected $appends = ['is_admin'];

    /**
     * Ogni persona dello studio è anche un tecnico in anagrafica.
     *
     * Sta qui e non nel controller degli utenti perché gli accessi si creano da
     * più parti — la pagina Utenti, `admin:crea` da console, un domani
     * un'importazione — e l'anagrafica dev'essere piena in tutti i casi, non
     * solo in quello che ci si è ricordati di agganciare.
     *
     * Eliminare un utente non elimina il suo tecnico: la chiave si annulla e la
     * scheda resta, perché le lavorazioni che gli sono assegnate hanno bisogno
     * di un nome anche dopo che l'accesso non c'è più (vedi `Tecnico`).
     */
    protected static function booted(): void
    {
        static::created(function (self $utente): void {
            if ($utente->organization_id !== null) {
                Tecnico::perUtente($utente);
            }
        });

        // Gli attestati dei corsi di aggiornamento: le righe se ne vanno con
        // la foreign key, i file no.
        static::deleting(function (self $utente): void {
            $percorsi = CorsoAggiornamento::query()
                ->where('user_id', $utente->getKey())
                ->whereNotNull('attestato_path')
                ->pluck('attestato_path')
                ->all();

            if ($percorsi !== []) {
                Storage::disk('public')->delete($percorsi);
            }

            // Il logo personale: anche lui è un file, e senza la persona non
            // lo intesta più nessuno.
            $utente->eliminaLogoPersonale(salva: false);
        });

        static::updated(function (self $utente): void {
            if (! $utente->wasChanged('name')) {
                return;
            }

            $tecnico = Tecnico::withoutGlobalScopes()
                ->where('organization_id', $utente->organization_id)
                ->where('user_id', $utente->getKey())
                ->first();

            // Solo se il nome sulla scheda è ancora quello ricavato da qui:
            // una correzione fatta a mano vale più della nostra divisione su
            // uno spazio, e riscriverla sarebbe rifare un errore già corretto.
            if ($tecnico?->seguivaIlNomeDi((string) $utente->getOriginal('name'))) {
                [$titolo, $nome, $cognome] = Tecnico::scomponiNome((string) $utente->name);
                $tecnico->update(['titolo' => $titolo, 'nome' => $nome, 'cognome' => $cognome]);
            }
        });
    }

    /**
     * Una preferenza personale, con il suo valore predefinito.
     *
     * Il default sta **qui e non nel database**: una colonna JSON nuova nasce
     * nulla per tutti gli utenti già esistenti, e chiedere a una migrazione di
     * riempirla vorrebbe dire scrivere la stessa scelta in due posti.
     */
    public function preferenza(string $chiave, mixed $predefinito = null): mixed
    {
        return ($this->preferenze ?? [])[$chiave] ?? $predefinito;
    }

    /**
     * Se vuole ricevere le notifiche su un canale **sempre presente**.
     *
     * L'email è l'unico recapito che il sistema sa di avere per certo, e per
     * questo è accesa di suo: chi non configura niente riceve comunque i propri
     * promemoria. Ma «di suo» non vuol dire «per forza» — chi guarda la
     * campanella ogni giorno, o riceve tutto su Telegram, deve poterla
     * spegnere, e il posto dove farlo è quello dove si governano gli altri
     * canali.
     *
     * La scelta sta nelle preferenze e non in `canali_notifica`, dove questi
     * canali non hanno una riga: una riga cancellabile contraddirebbe il fatto
     * che il canale non si aggiunge e non si elimina. Qui si spegne, non
     * sparisce.
     */
    public function vuoleCanale(string $chiave): bool
    {
        return ! in_array($chiave, $this->preferenza('canali_spenti', []), true);
    }

    /** Accende o spegne un canale sempre presente. */
    public function impostaCanale(string $chiave, bool $acceso): void
    {
        $spenti = array_values(array_diff($this->preferenza('canali_spenti', []), [$chiave]));

        $this->preferenze = array_merge($this->preferenze ?? [], [
            'canali_spenti' => $acceso ? $spenti : [...$spenti, $chiave],
        ]);

        $this->save();
    }

    // --- Intestazione personale -------------------------------------------

    /** I campi dell'intestazione personale, oltre al logo che è un file. */
    public const CAMPI_PROFILO_PERSONALE = ['nome', 'sottotitolo', 'sito_web'];

    /**
     * Come la persona si presenta in testa ai documenti dei cantieri che sono
     * suoi e non dello studio (`Cantiere::intestazione()`).
     *
     * Il nome, se non l'ha scritto, è quello da documento della sua scheda in
     * anagrafica — «Ing. Mario Rossi» — e in mancanza il nome dell'accesso:
     * l'intestazione personale deve funzionare anche per chi non è mai passato
     * dalle impostazioni, e un cantiere personale senza nome non dice di chi è.
     *
     * Sempre tutte le chiavi, vuote quando mancano, come `Organization::profilo()`.
     *
     * @return array{nome: string, sottotitolo: string, sito_web: string}
     */
    public function profiloPersonale(): array
    {
        $salvato = is_array($this->profilo_personale) ? $this->profilo_personale : [];

        $profilo = collect(self::CAMPI_PROFILO_PERSONALE)
            ->mapWithKeys(fn (string $campo) => [$campo => trim((string) ($salvato[$campo] ?? ''))])
            ->all();

        if ($profilo['nome'] === '') {
            $profilo['nome'] = $this->nomeDaDocumento();
        }

        return $profilo;
    }

    /** Il nome con il titolo, dalla sua scheda in anagrafica se ce l'ha. */
    public function nomeDaDocumento(): string
    {
        $tecnico = Tecnico::withoutGlobalScopes()
            ->where('organization_id', $this->organization_id)
            ->where('user_id', $this->getKey())
            ->first();

        return $tecnico?->nominativo_esteso ?: (string) $this->name;
    }

    /** Il file del logo personale, se c'è ancora sul disco. */
    public function logoPersonalePath(): ?string
    {
        return Intestazione::fileSulDisco(($this->profilo_personale ?? [])['logo_path'] ?? null);
    }

    public function intestazionePersonale(): Intestazione
    {
        return Intestazione::diPersona($this);
    }

    /** Cambia i campi del profilo personale lasciando il logo dov'è. */
    public function impostaProfiloPersonale(array $campi): void
    {
        $this->profilo_personale = array_filter(
            array_merge($this->profilo_personale ?? [], $campi),
            fn ($valore) => $valore !== null && $valore !== '',
        ) ?: null;
        $this->save();
    }

    /** Toglie il logo personale: il file dal disco e il percorso dal profilo. */
    public function eliminaLogoPersonale(bool $salva = true): void
    {
        $percorso = ($this->profilo_personale ?? [])['logo_path'] ?? null;

        if (is_string($percorso) && $percorso !== '') {
            Storage::disk('public')->delete($percorso);
        }

        if ($salva) {
            $this->impostaProfiloPersonale(['logo_path' => null]);
        }
    }

    // --- Relazioni ---------------------------------------------------------

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * I mezzi su cui vuole ricevere le notifiche: ntfy, Telegram, quanti ne
     * vuole e anche più d'uno dello stesso tipo.
     */
    public function canaliNotifica(): HasMany
    {
        return $this->hasMany(CanaleNotifica::class);
    }

    public function cantieri()
    {
        return $this->belongsToMany(Cantiere::class)->withTimestamps();
    }

    public function imprese()
    {
        return $this->belongsToMany(Impresa::class)->withTimestamps();
    }

    public function artigiani()
    {
        return $this->belongsToMany(Artigiano::class)->withTimestamps();
    }

    // --- Accesso -----------------------------------------------------------

    /**
     * Email di recupero password.
     *
     * Sovrascritta per usare il Mailable del progetto invece della notifica
     * predefinita di Laravel: il link deve puntare alla SPA, non a una rotta
     * del backend, perché è Vue a raccogliere la nuova password.
     */
    public function sendPasswordResetNotification($token): void
    {
        Mail::to($this->email)->send(new AccessoUtente($this, $token));
    }

    /**
     * Invito a un account appena creato: stesso meccanismo del recupero — un
     * token a tempo che autorizza a scrivere una password — ma con parole
     * diverse, perché per chi lo riceve è un'altra cosa.
     *
     * Nasce da qui la regola che un amministratore non sceglie la password
     * altrui: la sceglie la persona, e nessun altro la conosce.
     */
    public function inviaInvito(): void
    {
        $token = Password::broker()->createToken($this);

        Mail::to($this->email)->send(new AccessoUtente($this, $token, AccessoUtente::MODO_INVITO));
    }

    // --- Ruolo -------------------------------------------------------------

    /**
     * Ruolo dell'utente, con fallback al livello meno privilegiato: un valore
     * sconosciuto in colonna non deve mai tradursi in permessi in più.
     *
     * Se la richiesta è in una modalità ridotta (vedi `$modalita`) vale
     * quella: è l'unico punto da cui passano i permessi, e così la riduzione
     * arriva ovunque senza che nessun altro debba saperne.
     */
    public function ruolo(): Ruolo
    {
        return $this->modalita ?? $this->ruoloReale();
    }

    /**
     * Il ruolo scritto in colonna, ignorando la modalità. Serve dove conta chi
     * la persona è davvero: per offrirle l'interruttore e per i moduli, che la
     * modalità non deve togliere.
     */
    public function ruoloReale(): Ruolo
    {
        return $this->role instanceof Ruolo ? $this->role : Ruolo::Viewer;
    }

    /**
     * Il ruolo con cui sta lavorando in questa richiesta, se ne ha scelto uno
     * più basso del suo: un amministratore «da editor», o il superadmin che
     * guarda lo studio da amministratore o i suoi cantieri da editor. Vive
     * solo nella richiesta, acceso da `ModalitaEditor` quando l'interfaccia
     * lo chiede; non è un attributo, così un save() dell'utente non lo scrive
     * mai in colonna.
     */
    public ?Ruolo $modalita = null;

    /**
     * I ruoli che può impersonare, dal più alto: quelli sotto il suo fra
     * amministratore ed editor. Il viewer no: per vedere senza toccare basta
     * non toccare, e un interruttore in più è solo un posto dove perdersi.
     *
     * Serve uno studio: un superadmin senza organizzazione, ridotto ad admin
     * o editor, non vedrebbe niente di nessuno.
     *
     * @return list<Ruolo>
     */
    public function modalitaDisponibili(): array
    {
        if ($this->organization_id === null) {
            return [];
        }

        $reale = $this->ruoloReale()->livello();

        return array_values(array_filter(
            [Ruolo::Admin, Ruolo::Editor],
            fn (Ruolo $r) => $r->livello() < $reale,
        ));
    }

    /**
     * Come appare il ruolo a un collega. Il superadmin governa
     * l'installazione, non lo studio: a chi sta nello studio si presenta come
     * il suo amministratore, e solo un altro superadmin lo vede per quello
     * che è.
     */
    public function ruoloVistoDa(self $chiGuarda): Ruolo
    {
        $reale = $this->ruoloReale();

        return $reale === Ruolo::Superadmin && ! $chiGuarda->isSuperadmin() ? Ruolo::Admin : $reale;
    }

    public function isSuperadmin(): bool
    {
        return $this->ruolo() === Ruolo::Superadmin;
    }

    /** Amministra la propria organizzazione (admin o superadmin). */
    public function amministra(): bool
    {
        return $this->ruolo()->amministra();
    }

    /**
     * Amministra lo studio indicato: è admin **di quello studio**, o è il
     * superadmin.
     *
     * È la domanda giusta ogni volta che si guarda un dato preciso. Un cantiere
     * può essere di un altro studio e condiviso con questa persona come ospite
     * (docs/ospiti.md): lì l'amministratore del proprio studio è un membro come
     * gli altri, con le capacità che gli sono state date, e non deve poter
     * cambiare i permessi, eliminare o vedere quello che il proprietario non
     * gli ha aperto. `amministra()` da solo risponde sì anche lì.
     */
    public function amministraStudio(?int $organizzazione): bool
    {
        if ($this->isSuperadmin()) {
            return true;
        }

        return $organizzazione !== null && $this->amministra() && (int) $this->organization_id === $organizzazione;
    }

    /**
     * Se un dato dello studio indicato, per questa persona, è di un altro
     * studio: cioè se lo vede da ospite. Il superadmin non è mai ospite.
     */
    public function ospiteDi(?int $organizzazione): bool
    {
        return ! $this->isSuperadmin() && $organizzazione !== null && (int) $this->organization_id !== $organizzazione;
    }

    public function puoScrivere(): bool
    {
        return $this->ruolo()->puoScrivere();
    }

    /**
     * Un utente può agire su un altro solo se lo sovrasta di ruolo, e solo
     * dentro la propria organizzazione. Il superadmin è l'unica eccezione a
     * entrambe le regole.
     */
    public function puoGestire(self $altro): bool
    {
        if ($this->isSuperadmin()) {
            return true;
        }

        if (! $this->ruolo()->gestisceUtenti()) {
            return false;
        }

        if ($this->organization_id !== $altro->organization_id) {
            return false;
        }

        return $this->ruolo()->livello() > $altro->ruolo()->livello();
    }

    protected function isAdmin(): Attribute
    {
        return Attribute::get(fn () => $this->amministra());
    }

    // --- Moduli ------------------------------------------------------------

    /**
     * Moduli effettivamente utilizzabili dall'utente.
     *
     * È l'intersezione fra ciò che il piano dell'organizzazione concede e ciò
     * che l'amministratore ha abilitato sulla singola persona, più i moduli
     * core che non dipendono da nessuno dei due. Il superadmin li ha tutti:
     * amministra l'installazione, non un tenant.
     *
     * @return list<string>
     */
    public function moduliAttivi(): array
    {
        // Il ruolo vero: la modalità editor cambia cosa si vede, non quali
        // moduli si hanno.
        if ($this->ruoloReale() === Ruolo::Superadmin) {
            return Moduli::chiavi();
        }

        $organizzazione = $this->organization?->moduliAttivi() ?? Moduli::chiaviCore();

        $concessi = DB::table('module_user')
            ->where('user_id', $this->getKey())
            ->where('attivo', true)
            ->pluck('module')
            ->all();

        return array_values(array_unique([
            ...Moduli::chiaviCore(),
            ...array_intersect($organizzazione, $concessi),
        ]));
    }

    public function haModulo(string $chiave): bool
    {
        return in_array($chiave, $this->moduliAttivi(), true);
    }

    /**
     * Sostituisce l'elenco dei moduli concessi all'utente.
     * I moduli core non vengono registrati: sono impliciti.
     *
     * Non si registra un modulo che l'organizzazione dell'utente non ha:
     * resterebbe una concessione dormiente, che tornerebbe viva da sola il
     * giorno in cui lo studio accendesse quel modulo, senza che nessuno
     * l'abbia decisa per questa persona. Chi concede riceve l'errore prima,
     * dalla validazione (UserController); qui è la rete per tutte le altre
     * strade.
     *
     * @param  list<string>  $chiavi
     */
    public function sincronizzaModuli(array $chiavi): void
    {
        $delloStudio = $this->organization()->first()?->moduliAttivi() ?? [];

        $validi = array_values(array_filter(
            array_unique($chiavi),
            fn (string $c) => Moduli::esiste($c) && ! Moduli::isCore($c) && in_array($c, $delloStudio, true)
        ));

        DB::table('module_user')->where('user_id', $this->getKey())->delete();

        if ($validi === []) {
            return;
        }

        $adesso = now();

        DB::table('module_user')->insert(array_map(fn (string $chiave) => [
            'user_id' => $this->getKey(),
            'module' => $chiave,
            'attivo' => true,
            'created_at' => $adesso,
            'updated_at' => $adesso,
        ], $validi));
    }
}
