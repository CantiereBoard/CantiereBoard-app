<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * Una versione precedente di una tavola (vedi la migrazione).
 *
 * Ha le stesse colonne di file del disegno — `formato`, `file_path`,
 * `dxf_path`, `layers` — e chi deve mostrare «una versione» le legge allo
 * stesso modo da tutti e due: vedi `Disegno::versioneNumero()`.
 */
class VersioneDisegno extends Model
{
    protected $table = 'versioni_disegni';

    protected $fillable = [
        'disegno_id', 'numero', 'user_id', 'formato', 'file_path', 'nome_file',
        'dimensione', 'dxf_path', 'layers', 'caricata_il',
    ];

    protected $casts = [
        'numero' => 'integer',
        'dimensione' => 'integer',
        'layers' => 'array',
        'caricata_il' => 'datetime',
    ];

    /** I percorsi non escono dall'API, come quelli del disegno. */
    protected $hidden = ['disegno_id', 'user_id', 'file_path', 'dxf_path', 'disegno', 'utente'];

    protected $appends = ['caricata_da'];

    public function disegno(): BelongsTo
    {
        return $this->belongsTo(Disegno::class);
    }

    public function utente(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function getCaricataDaAttribute(): ?string
    {
        return $this->utente?->name;
    }

    public function ePdf(): bool
    {
        return $this->formato === Disegno::FORMATO_PDF;
    }

    public function isVisibleTo(User $user): bool
    {
        return (bool) $this->disegno?->isVisibleTo($user);
    }

    public function userCanWrite(User $user): bool
    {
        return (bool) $this->disegno?->userCanWrite($user);
    }

    /** Toglie la versione con i suoi due file. */
    public function eliminaConIFile(): void
    {
        foreach ([$this->file_path, $this->dxf_path] as $percorso) {
            if ($percorso) {
                Storage::disk('public')->delete($percorso);
            }
        }

        $this->delete();
    }
}
