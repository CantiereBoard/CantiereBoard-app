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

    protected $fillable = ['cantiere_id', 'ambito', 'priorita', 'user_id', 'assegnato_a', 'testo', 'descrizione', 'fatto_il', 'fatto_da', 'foto_path', 'foto_nome'];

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
