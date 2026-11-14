<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una segnalazione: un difetto, una proposta, una domanda. Il suo gemello è un
 * ticket in Redmine, dove si gestisce; vedi la migrazione create_segnalazioni.
 */
class Segnalazione extends Model
{
    use BelongsToOrganization;

    protected $table = 'segnalazioni';

    /**
     * Gli stati che vede chi ha segnalato. Pochi di proposito: in Redmine gli
     * stati sono quelli che servono a chi lavora i ticket, e chi segnala vuole
     * sapere solo se è arrivata, se qualcuno ci sta lavorando, se è chiusa. Lo
     * stato esatto di Redmine («Risolto», «Rifiutato») si mostra accanto.
     */
    public const STATI = [
        'in_attesa' => 'In attesa di invio',
        'ricevuta' => 'Ricevuta',
        'in_lavorazione' => 'In lavorazione',
        'chiusa' => 'Chiusa',
    ];

    /** Dopo quanti tentativi falliti si smette di riprovare da soli. */
    public const TENTATIVI_MASSIMI = 50;

    protected $fillable = [
        'organization_id', 'user_id', 'tipo', 'titolo', 'descrizione', 'contesto', 'immagine_path',
        'ticket_id', 'stato', 'stato_ticket', 'stato_iniziale_id', 'risposte', 'ultima_nota_id', 'ticket_aggiornato_il',
        'inviata_il', 'tentativi', 'errore',
    ];

    protected $casts = [
        'contesto' => 'array',
        'risposte' => 'array',
        'inviata_il' => 'datetime',
    ];

    protected $hidden = ['immagine_path', 'stato_iniziale_id', 'ultima_nota_id', 'errore', 'tentativi', 'ticket_aggiornato_il'];

    public function autore(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function isInviata(): bool
    {
        return $this->ticket_id !== null;
    }
}
