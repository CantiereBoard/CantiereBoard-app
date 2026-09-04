<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un punto di un verbale di cantiere ripreso dalla lista note.
 *
 * ## Perché è una copia e non solo un collegamento
 *
 * Le note si eliminano — è come sono fatte: non si correggono, si cancellano e
 * se ne scrive un'altra, così la data racconta le cose come sono andate. Un
 * verbale già mandato che perdesse i suoi punti diventerebbe un documento che
 * non dice più quello che diceva, e il verbale è la prova di cosa è stato
 * detto.
 *
 * Quindi il testo, l'autore e la data si copiano qui quando il punto viene
 * ripreso. È la stessa ragione per cui `verbali.destinatari` conserva l'elenco
 * di allora invece di ricavarlo oggi dai contatti del cantiere.
 *
 * `nota_id` resta lo stesso: finché la nota c'è, si sa da quale riga della
 * lista è venuto il punto — e serve a non riprendere due volte la stessa.
 */
class PuntoNotaVerbale extends Model
{
    use HasFactory;

    protected $table = 'punti_nota_verbale';

    protected $fillable = ['verbale_id', 'nota_id', 'ordine', 'testo', 'autore', 'scritta_il'];

    protected $casts = ['scritta_il' => 'datetime'];

    public function verbale(): BelongsTo
    {
        return $this->belongsTo(Verbale::class);
    }

    /** La nota di partenza, se non è stata eliminata nel frattempo. */
    public function nota(): BelongsTo
    {
        return $this->belongsTo(NotaCantiere::class, 'nota_id');
    }
}
