<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Un link in sola lettura a una tavola, con lo stato in cui la si guardava.
 *
 * Chi lo riceve non è un utente: non ha login, non ha un'organizzazione, non
 * vede il cantiere. Vede quella tavola, con i livelli, l'inquadratura e gli
 * appunti che erano accesi quando il link è stato creato, e può spostarsi e
 * misurare. Vedi la migrazione per il perché dell'istantanea.
 *
 * I permessi per crearlo e revocarlo sono quelli di scrittura sul disegno:
 * mandare una tavola fuori dallo studio è una decisione sul cantiere, non un
 * modo di guardarlo.
 */
class LinkDisegno extends Model
{
    protected $table = 'link_disegni';

    protected $fillable = ['disegno_id', 'user_id', 'token', 'nome', 'stato', 'fogli'];

    protected $casts = [
        'stato' => 'array',
        'fogli' => 'array',
    ];

    /**
     * I tratti restano fuori dal JSON dell'elenco: sono migliaia di coordinate,
     * e a chi gestisce i link servono nome, data e indirizzo. La pagina
     * pubblica li legge per conto suo.
     */
    protected $hidden = ['disegno_id', 'user_id', 'disegno', 'utente', 'stato', 'fogli'];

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
