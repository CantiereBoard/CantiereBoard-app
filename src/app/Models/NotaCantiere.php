<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una nota libera su un cantiere.
 *
 * Si aggiunge e si elimina, non si modifica: una nota è un appunto datato e
 * firmato, e riscriverla dopo giorni farebbe dire a qualcuno una cosa che non
 * ha detto. Chi sbaglia la cancella e ne scrive un'altra.
 */
class NotaCantiere extends Model
{
    use HasFactory;

    /**
     * L'inflector inglese da "NotaCantiere" ricaverebbe `nota_cantieres`.
     * Come per mansioni e canali, il nome italiano va dichiarato.
     */
    protected $table = 'note_cantiere';

    protected $fillable = ['cantiere_id', 'user_id', 'testo'];

    public function cantiere(): BelongsTo
    {
        return $this->belongsTo(Cantiere::class);
    }

    /** Chi l'ha scritta. Null se quell'utente è stato eliminato. */
    public function autore(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
