<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Un indirizzo email di un'impresa, di un artigiano o di un tecnico.
 *
 * Con un'etichetta facoltativa — «amministrazione», «capocantiere» — che è
 * quello che serve a chi scrive un verbale per decidere se mandarglielo.
 * Vedi la migrazione che l'ha introdotto per il perché.
 */
class IndirizzoEmail extends Model
{
    protected $table = 'indirizzi_email';

    protected $fillable = ['email', 'etichetta', 'ordine'];

    protected $hidden = ['contattabile_type', 'contattabile_id', 'created_at', 'updated_at'];

    public function contattabile(): MorphTo
    {
        return $this->morphTo();
    }
}
