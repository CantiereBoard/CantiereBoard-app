<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DocumentType extends Model
{
    use HasFactory, BelongsToOrganization;

    public const SCOPE_CANTIERE = 'cantiere';
    public const SCOPE_IMPRESA = 'impresa';
    public const SCOPE_ARTIGIANO = 'artigiano';

    protected $fillable = [
        'organization_id',
        'nome',
        'scope',
        'ordine',
        'obbligatorio',
        'richiede_scadenza',
        'descrizione',
    ];

    protected $casts = [
        'ordine' => 'integer',
        'obbligatorio' => 'boolean',
        'richiede_scadenza' => 'boolean',
    ];

    public function documenti(): HasMany
    {
        return $this->hasMany(Document::class);
    }
}
