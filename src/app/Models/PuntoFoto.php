<?php

namespace App\Models;

use App\Models\Concerns\HaAllegati;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * Un punto su una tavola, con le sue foto.
 *
 * Le coordinate sono del disegno, come i tratti degli appunti: il punto resta
 * sul pilastro a qualunque ingrandimento. Le foto sono allegati (vedi
 * `HaAllegati`), e se ne vanno con il punto, file compresi; l'anteprima — il
 * ritaglio della tavola attorno al punto — la toglie `eliminaConIFile()`.
 */
class PuntoFoto extends Model
{
    use HaAllegati;

    protected $table = 'punti_foto';

    protected $fillable = [
        'cantiere_id', 'disegno_id', 'user_id', 'x', 'y',
        // Il cono ottico (vedi la migrazione add_cono_ai_punti_foto).
        'direzione', 'apertura', 'da_posizionare',
        // Vedi la migrazione add_origine_e_chiave_ai_punti_foto.
        'coordinate_locali', 'chiave',
        'titolo', 'anteprima_path',
    ];

    protected $casts = [
        'x' => 'float',
        'y' => 'float',
        'direzione' => 'float',
        'apertura' => 'float',
        'da_posizionare' => 'boolean',
        'coordinate_locali' => 'boolean',
    ];

    protected $hidden = ['anteprima_path', 'chiave'];

    protected static function booted(): void
    {
        // L'anteprima è un file solo, e se ne va con il punto comunque lo si
        // tolga col modello. Le foto le toglie `HaAllegati`.
        static::deleting(function (self $punto): void {
            if ($punto->anteprima_path) {
                Storage::disk('public')->delete($punto->anteprima_path);
            }
        });
    }

    public function cantiere(): BelongsTo
    {
        return $this->belongsTo(Cantiere::class);
    }

    public function disegno(): BelongsTo
    {
        return $this->belongsTo(Disegno::class);
    }

    public function autore(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Si vede chi vede la tavola. Il modulo lo chiede il middleware; che il
     * cantiere usi anche le fotografie lo controlla il controller.
     */
    public function isVisibleTo(User $user): bool
    {
        return $this->disegno !== null && $this->disegno->isVisibleTo($user);
    }

    /**
     * Se la persona può guardare il punto e le sue foto: la tavola visibile,
     * e i moduli dei disegni e delle fotografie accesi per lei e per il
     * cantiere. La stessa regola per la cronologia, l'anteprima e gli
     * allegati, che altrimenti dicevano tre cose diverse.
     */
    public static function accessibileA(self $punto, User $user): bool
    {
        $moduli = $user->moduliAttivi();

        return $punto->isVisibleTo($user)
            && in_array('disegni', $moduli, true)
            && in_array('fotografie', $moduli, true)
            && (bool) $punto->cantiere?->usaModulo('fotografie');
    }

    /** Un'impronta dell'anteprima, per l'indirizzo: rifatta, non resta in cache. */
    public function versioneAnteprima(): ?string
    {
        return $this->anteprima_path ? substr(md5($this->anteprima_path), 0, 12) : null;
    }
}
