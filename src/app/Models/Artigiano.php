<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use App\Support\CantieriOspite;
use App\Models\Concerns\ApertoAgliOspiti;
use App\Models\Concerns\Archiviabile;
use App\Models\Concerns\HaContatti;
use App\Models\Concerns\BelongsToOrganization;
use App\Models\Concerns\BelongsToUsers;
use App\Models\Concerns\VisibileATuttaLOrganizzazione;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

class Artigiano extends Model implements ApertoAgliOspiti
{
    /**
     * La rubrica dello studio, non quella di chi l'ha scritta: la vede tutta
     * l'organizzazione. Il pivot con gli utenti resta e dice **chi l'ha
     * creata**, che l'elenco mostra accanto al nome — non più chi può vederla.
     */
    use HasFactory, Archiviabile, HaContatti, BelongsToOrganization;
    use BelongsToUsers, VisibileATuttaLOrganizzazione {
        VisibileATuttaLOrganizzazione::scopeVisibiliA insteadof BelongsToUsers;
        VisibileATuttaLOrganizzazione::isVisibleTo insteadof BelongsToUsers;
    }

    /**
     * Da ospite passano solo quelle collegate a un cantiere a cui si
     * partecipa: si caricano con il cantiere, ma non entrano nella rubrica
     * (scopeVisibiliA) e non si modificano (isVisibleTo). Vedi ApertoAgliOspiti.
     */
    public static function righePerOspite(Builder $query, User $utente): void
    {
        $query->whereIn('artigiani.id', CantieriOspite::collegati($utente, 'cantiere_artigiano', 'artigiano_id'));
    }

    /** Capacità assegnabili agli utenti con cui l'artigiano è condiviso. */
    public const CAPABILITIES = ['condividi'];

    protected $table = 'artigiani';

    protected $fillable = [
        'nome',
        'cognome',
        // La ditta individuale, quando ce l'ha: «Rossi Mario Impianti». Il
        // nominativo resta quello della persona — è con quello che si cerca.
        'ragione_sociale',
        'partita_iva',
        'codice_fiscale',
        'indirizzo',
        'comune',
        'pec',
        'note',
        // Colore identificativo, usato dal modulo gantt per dipingere
        // le lavorazioni assegnate a questa anagrafica.
        'colore',
    ];

    protected $appends = ['nominativo'];

    public function getNominativoAttribute(): string
    {
        return trim("{$this->cognome} {$this->nome}");
    }

    /**
     * I mestieri: idraulico, elettricista, edile… Relazione polimorfa perché la
     * stessa mansione descrive anche gli artigiani, che sono un'altra tabella.
     */
    protected $casts = [
        'archiviato_il' => 'datetime',
    ];

    /**
     * Il nome della persona, non quello della ditta.
     *
     * Un artigiano può avere una ragione sociale — la sua ditta individuale —
     * ma in cantiere lo si chiama per nome, ed è per nome che lo si cerca in
     * un elenco. La ditta si legge nella sua scheda e nel fascicolo, dove
     * serve a chi emette una fattura. Vedi `Impresa::etichetta()`.
     */
    public function etichetta(): string
    {
        return $this->nominativo;
    }

    public function mansioni(): MorphToMany
    {
        // Il nome della tabella pivot è indicato esplicitamente: senza, Laravel
        // lo deriva pluralizzando 'mansionabile' all'inglese e cerca
        // «mansionabiles», che non esiste. È la stessa trappola dei parametri
        // di rotta in routes/api.php — l'inflector non conosce l'italiano.
        return $this->morphToMany(Mansione::class, 'mansionabile', 'mansionabili')->withTimestamps();
    }

    public function cantieri(): BelongsToMany
    {
        return $this->belongsToMany(Cantiere::class, 'cantiere_artigiano')
            ->withPivot('attivo')
            ->withTimestamps();
    }

    public function documenti(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }
}
