<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un gruppo di livelli di un disegno: «murature», «idraulica», «elettrico».
 *
 * Applicarlo accende i livelli elencati e spegne tutti gli altri. È una scelta
 * di visualizzazione, non una modifica: il file non si tocca.
 *
 * Non ha permessi propri: eredita quelli del disegno, che a sua volta eredita
 * quelli del cantiere.
 */
class GruppoLivelli extends Model
{
    use HasFactory;

    /** L'inflector inglese non sa niente dei plurali italiani. */
    protected $table = 'gruppi_livelli';

    protected $fillable = ['disegno_id', 'nome', 'livelli'];

    protected $casts = ['livelli' => 'array'];

    protected $hidden = ['disegno_id'];

    public function disegno(): BelongsTo
    {
        return $this->belongsTo(Disegno::class);
    }

    public function isVisibleTo(User $user): bool
    {
        return (bool) $this->disegno?->isVisibleTo($user);
    }
}
