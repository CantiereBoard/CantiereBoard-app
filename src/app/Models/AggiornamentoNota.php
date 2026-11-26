<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Il seguito di una nota di cantiere: «il POS è arrivato», «la ditta ha
 * rifatto il parapetto».
 *
 * Come la nota, si aggiunge e si elimina ma non si riscrive, e porta la data
 * del fatto che racconta, scelta da chi scrive.
 */
class AggiornamentoNota extends Model
{
    /** L'inflector inglese ne farebbe `aggiornamento_notas`. */
    protected $table = 'aggiornamenti_nota';

    protected $fillable = ['nota_cantiere_id', 'user_id', 'testo', 'data'];

    protected $casts = ['data' => 'date'];

    public function nota(): BelongsTo
    {
        return $this->belongsTo(NotaCantiere::class, 'nota_cantiere_id');
    }

    /** Chi l'ha scritto. Null se quell'utente è stato eliminato. */
    public function autore(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
