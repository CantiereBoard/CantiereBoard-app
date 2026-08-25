<?php

namespace App\Models;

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
    use HasFactory;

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

    protected $fillable = ['cantiere_id', 'ambito', 'user_id', 'assegnato_a', 'testo', 'fatto_il', 'fatto_da', 'foto_path', 'foto_nome'];

    protected $casts = ['fatto_il' => 'datetime'];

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

    public function scopeDaFare(Builder $query): Builder
    {
        return $query->whereNull('fatto_il');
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
