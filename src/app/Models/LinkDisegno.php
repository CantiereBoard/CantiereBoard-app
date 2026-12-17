<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Un link in sola lettura a una tavola.
 *
 * Chi lo riceve non è un utente: non ha login, non ha un'organizzazione, non
 * vede il cantiere. Vede quella tavola, nella versione, con i livelli,
 * l'inquadratura e i fogli di appunti scelti da chi l'ha mandata, e può
 * spostarsi, misurare se chi l'ha mandato gliel'ha concesso, e accendere o
 * spegnere i soli livelli che chi l'ha mandato ha messo fra gli interruttori. I fogli sono riferimenti: quello che ci si corregge
 * sopra si vede anche dal link (vedi la migrazione).
 *
 * I permessi per crearlo e revocarlo sono quelli di scrittura sul disegno:
 * mandare una tavola fuori dallo studio è una decisione sul cantiere, non un
 * modo di guardarlo.
 */
class LinkDisegno extends Model
{
    protected $table = 'link_disegni';

    protected $fillable = ['disegno_id', 'user_id', 'token', 'nome', 'versione', 'stato', 'lucidi', 'interruttori', 'etichette', 'misura'];

    protected $casts = [
        'versione' => 'integer',
        'stato' => 'array',
        'lucidi' => 'array',
        // I livelli che chi riceve il link può accendere e spegnere.
        'interruttori' => 'array',
        // Il nome con cui chi riceve vede ciascun interruttore: `[{livello, nome}]`.
        'etichette' => 'array',
        // Se chi riceve il link ha il metro.
        'misura' => 'boolean',
    ];

    /**
     * Lo stato va anche nell'elenco: chi gestisce i link ci legge quali
     * livelli il link mostra, per cambiarli senza rifare l'inquadratura. È
     * l'elenco di chi scrive sulla tavola, non la pagina pubblica, che lo
     * legge per conto suo.
     */
    protected $hidden = ['disegno_id', 'user_id', 'disegno', 'utente'];

    protected $appends = ['creato_da'];

    public function disegno(): BelongsTo
    {
        return $this->belongsTo(Disegno::class);
    }

    public function utente(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function getCreatoDaAttribute(): ?string
    {
        return $this->utente?->name;
    }

    /**
     * Un token nuovo, che non c'è già.
     *
     * Quaranta caratteri da `Str::random`, che attinge al generatore
     * crittografico: più di duecento bit. Il token pubblico del cantiere ne ha
     * dieci e bastano contro chi tira a indovinare; qui si è larghi perché il
     * link non ha un interruttore generale da spegnere — ce ne possono essere
     * tanti, mandati a persone diverse — e la lunghezza non costa niente a chi
     * lo riceve, che lo tocca e basta.
     */
    public static function nuovoToken(): string
    {
        do {
            $token = Str::random(40);
        } while (static::where('token', $token)->exists());

        return $token;
    }

    public function isVisibleTo(User $user): bool
    {
        return (bool) $this->disegno?->isVisibleTo($user);
    }

    public function userCanWrite(User $user): bool
    {
        return (bool) $this->disegno?->userCanWrite($user);
    }
}
