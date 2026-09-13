<?php

namespace App\Models;

use App\Models\Concerns\Archiviabile;
use App\Models\Concerns\BelongsToOrganization;
use App\Models\Concerns\BelongsToUsers;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Un tecnico: progettista, strutturista, geologo, collaudatore, geometra delle
 * pratiche. Chi sul cantiere porta una firma invece di una squadra.
 *
 * Sta accanto alle imprese e agli artigiani e si comporta come loro — stesso
 * tenant, stessa condivisione, stesso colore, stessa archiviazione — perché
 * compare nelle stesse pagine e nelle stesse barre del cronoprogramma.
 *
 * Può essere **un utente del gestionale** (un collega dello studio) oppure
 * **esterno** (il consulente delle strutture, che qui dentro non entra). Il
 * legame con l'utente è in `user_id` e serve a non avere la stessa persona due
 * volte; il nome però sta sempre qui, anche quando il legame c'è, così la
 * scheda si legge per conto suo e non cambia sotto i piedi il giorno che
 * quell'accesso viene disattivato.
 *
 * Documenti non ne porta, a differenza delle altre due anagrafiche: la
 * polizza e l'iscrizione all'albo di un professionista non sono la stessa cosa
 * del DURC di un'impresa, e la spunta della sicurezza non li chiede. Il giorno
 * che servissero, il posto è `documentable`.
 */
class Tecnico extends Model
{
    use HasFactory, Archiviabile, BelongsToOrganization, BelongsToUsers;

    /** Capacità assegnabili agli utenti con cui il tecnico è condiviso. */
    public const CAPABILITIES = ['condividi'];

    protected $table = 'tecnici';

    protected $fillable = [
        'user_id',
        'nome',
        'cognome',
        'ruolo',
        'studio',
        'albo',
        'partita_iva',
        'codice_fiscale',
        'indirizzo',
        'comune',
        'email',
        'pec',
        'telefono',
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
    protected $appends = ['nominativo'];

    public function getNominativoAttribute(): string
    {
        return trim("{$this->cognome} {$this->nome}");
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
            ->withPivot('attivo')
            ->withTimestamps();
    }
}
