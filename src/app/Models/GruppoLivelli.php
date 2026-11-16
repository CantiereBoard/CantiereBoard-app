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

    /**
     * Come si colora il disegno quando il gruppo è applicato. Le chiavi
     * finiscono nel database e nel browser: non si cambiano.
     */
    public const COLORI = ['originali', 'grigi', 'monocromo'];

    /**
     * La trasparenza più alta che si può dare a un livello. Non 100: un livello
     * trasparente del tutto è un livello spento, e c'è già l'interruttore.
     */
    public const TRASPARENZA_MASSIMA = 90;

    protected $fillable = ['disegno_id', 'nome', 'livelli', 'trasparenze', 'colori', 'livelli_a_colori'];

    protected $casts = ['livelli' => 'array', 'trasparenze' => 'array', 'livelli_a_colori' => 'array'];

    protected $attributes = ['colori' => 'originali'];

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
