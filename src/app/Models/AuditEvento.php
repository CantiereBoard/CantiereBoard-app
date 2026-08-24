<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una riga del registro delle attività.
 *
 * Si scrive e non si tocca più: niente `update`, niente `updated_at`. Un
 * registro modificabile non è un registro.
 *
 * Porta `BelongsToOrganization`, e con quello si porta gratis tutta la regola
 * di visibilità chiesta: lo scope globale confina ogni query all'organizzazione
 * di chi guarda, e il superadmin l'attraversa perché amministra l'installazione
 * invece di un tenant. Nel controller non serve nemmeno una condizione.
 */
class AuditEvento extends Model
{
    use BelongsToOrganization;

    /** L'inflector inglese ricaverebbe `audit_eventos`. */
    protected $table = 'audit_eventi';

    /** Solo created_at: vedi la migration. */
    public const UPDATED_AT = null;

    protected $fillable = [
        'organization_id',
        'user_id',
        'utente_nome',
        'utente_email',
        'azione',
        'risorsa',
        'risorsa_id',
        'metodo',
        'percorso',
        'esito',
        'ip',
        'user_agent',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'esito' => 'integer',
        'risorsa_id' => 'integer',
    ];

    /** Chi l'ha fatto. Null se quell'utente è stato eliminato: restano nome ed email. */
    public function utente(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
