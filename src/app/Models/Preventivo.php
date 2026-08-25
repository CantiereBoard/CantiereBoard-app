<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Un preventivo a forfait: una cifra pattuita con un'impresa o un artigiano
 * per un pacchetto di lavori.
 *
 * È l'alternativa al prezzo per lavorazione. Dove c'è un forfait le singole
 * lavorazioni non hanno un importo proprio — sono comprese in quella cifra — e
 * si limitano a puntare qui. L'importo lavori del cantiere è la somma dei
 * forfait più le lavorazioni che un prezzo proprio ce l'hanno.
 *
 * Non appartiene a un modulo: l'accordo economico è del cantiere, e resta
 * leggibile anche a chi la pianificazione non ce l'ha.
 */
class Preventivo extends Model
{
    use HasFactory;

    /** L'inflector inglese farebbe `preventivos`. */
    protected $table = 'preventivi';

    protected $fillable = [
        'cantiere_id',
        'fornitore_type',
        'fornitore_id',
        'oggetto',
        'importo',
        'riferimento',
        'data',
        'note',
    ];

    protected $casts = [
        'data' => 'date',
        // Come per le lavorazioni: i soldi non passano da un float.
        'importo' => 'decimal:2',
    ];

    public function cantiere(): BelongsTo
    {
        return $this->belongsTo(Cantiere::class);
    }

    /** L'impresa o l'artigiano che ha fatto l'offerta (alias 'impresa' / 'artigiano'). */
    public function fornitore(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Le lavorazioni comprese in questo forfait.
     *
     * Non hanno un importo proprio: quello che vale il loro insieme è
     * l'importo di questo preventivo.
     */
    public function lavorazioni(): HasMany
    {
        return $this->hasMany(Lavorazione::class);
    }

    /**
     * Il nome con cui il fornitore si legge, quale che sia la sua anagrafica.
     *
     * `null` quando l'impresa o l'artigiano non c'è più: il preventivo resta —
     * l'accordo è stato preso e la cifra conta ancora nei totali — ma chi lo
     * legge deve vedere che il nome manca, non un vuoto silenzioso.
     */
    public function nomeFornitore(): ?string
    {
        $fornitore = $this->fornitore;

        if ($fornitore instanceof Impresa) {
            return $fornitore->ragione_sociale;
        }

        if ($fornitore instanceof Artigiano) {
            return $fornitore->nominativo;
        }

        return null;
    }
}
