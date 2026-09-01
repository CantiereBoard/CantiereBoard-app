<?php

namespace App\Models;

use App\Enums\Ruolo;
use App\Mail\AccessoUtente;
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
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'role' => Ruolo::class,
        'preferenze' => 'array',
        'deve_cambiare_password' => 'boolean',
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
     */
    public function ruolo(): Ruolo
    {
        return $this->role instanceof Ruolo ? $this->role : Ruolo::Viewer;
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
        if ($this->isSuperadmin()) {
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
     * @param  list<string>  $chiavi
     */
    public function sincronizzaModuli(array $chiavi): void
    {
        $validi = array_values(array_filter(
            array_unique($chiavi),
            fn (string $c) => Moduli::esiste($c) && ! Moduli::isCore($c)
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
