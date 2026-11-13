<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Models\Concerns\FormaDiVoce;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una lavorazione tipo (PSC) o un intervento di manutenzione tipo (fascicolo)
 * della libreria dello studio.
 *
 * Dello studio e non di chi la scrive: è il lavoro che i coordinatori dello
 * stesso studio si passano, ed è lo scopo della libreria. Si riempie anche dai
 * cantieri — una lavorazione scritta bene per un PSC si salva qui per il
 * prossimo.
 */
class VoceLibreria extends Model
{
    use BelongsToOrganization;
    use FormaDiVoce;

    protected $table = 'voci_libreria';

    protected $fillable = [
        'organization_id',
        'tipo',
        'categoria',
        'nome',
        'descrizione',
        'rischi',
        'altri_rischi',
        'misure',
        'campi',
        'created_by',
    ];

    protected $casts = [
        'rischi' => 'array',
        'campi' => 'array',
    ];

    public function creatore(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
