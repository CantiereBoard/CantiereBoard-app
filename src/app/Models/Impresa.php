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

class Impresa extends Model implements ApertoAgliOspiti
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
        $query->whereIn('imprese.id', CantieriOspite::collegati($utente, 'cantiere_impresa', 'impresa_id'));
    }

    /** Capacità assegnabili agli utenti con cui l'impresa è condivisa. */
    public const CAPABILITIES = ['condividi'];

    protected $table = 'imprese';

    protected $fillable = [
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

    /**
     * I mestieri: idraulico, elettricista, edile… Relazione polimorfa perché la
     * stessa mansione descrive anche gli artigiani, che sono un'altra tabella.
     */
    protected $casts = [
        'archiviato_il' => 'datetime',
    ];

    /**
     * Come si chiama questa anagrafica dove compare una riga sola: nel
     * diagramma, nel computo, nel calendario, nell'elenco dei documenti.
     *
     * Un metodo e non `ragione_sociale ?? nominativo` sparso in dieci posti:
     * quella catena si è rotta il giorno in cui anche l'artigiano ha avuto una
     * ragione sociale, e ognuno di quei dieci posti avrebbe cominciato a
     * chiamarlo con la ditta invece che con il suo nome, senza che nessuno lo
     * avesse deciso.
     */
    public function etichetta(): string
    {
        return $this->ragione_sociale;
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
        return $this->belongsToMany(Cantiere::class, 'cantiere_impresa')
            ->withPivot('ruolo', 'attivo')
            ->withTimestamps();
    }

    public function documenti(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }
}
