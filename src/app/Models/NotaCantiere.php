<?php

namespace App\Models;

use App\Models\Concerns\HaAllegati;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Una nota libera su un cantiere.
 *
 * Si aggiunge e si elimina, non si modifica: una nota è un appunto datato e
 * firmato, e riscriverla dopo giorni farebbe dire a qualcuno una cosa che non
 * ha detto. Chi sbaglia la cancella e ne scrive un'altra.
 *
 * Ha una categoria — appunto, rilievo… — e può portare foto, PDF e altri file:
 * anche quelli si scelgono scrivendola e non si cambiano dopo.
 *
 * La `data` è quella del fatto, scelta da chi scrive; `created_at` dice quando
 * la nota è stata salvata. Il seguito si scrive negli aggiornamenti, sotto.
 */
class NotaCantiere extends Model
{
    use HaAllegati, HasFactory;

    /**
     * L'inflector inglese da "NotaCantiere" ricaverebbe `nota_cantieres`.
     * Come per mansioni e canali, il nome italiano va dichiarato.
     */
    protected $table = 'note_cantiere';

    protected $fillable = ['cantiere_id', 'user_id', 'categoria_nota_id', 'testo', 'data'];

    protected $casts = ['data' => 'date'];

    public function cantiere(): BelongsTo
    {
        return $this->belongsTo(Cantiere::class);
    }

    public function categoria(): BelongsTo
    {
        return $this->belongsTo(CategoriaNota::class, 'categoria_nota_id')->withoutGlobalScopes();
    }

    /** Il seguito della nota, dal più vecchio: si legge come un racconto. */
    public function aggiornamenti(): HasMany
    {
        return $this->hasMany(AggiornamentoNota::class, 'nota_cantiere_id')->orderBy('data')->orderBy('id');
    }

    /** Chi l'ha scritta. Null se quell'utente è stato eliminato. */
    public function autore(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
