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

    protected $fillable = ['cantiere_id', 'disegno_id', 'user_id', 'x', 'y', 'titolo', 'anteprima_path'];

    protected $casts = [
        'x' => 'float',
        'y' => 'float',
    ];

    protected $hidden = ['anteprima_path'];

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

    /** Un'impronta dell'anteprima, per l'indirizzo: rifatta, non resta in cache. */
    public function versioneAnteprima(): ?string
    {
        return $this->anteprima_path ? substr(md5($this->anteprima_path), 0, 12) : null;
    }
}
