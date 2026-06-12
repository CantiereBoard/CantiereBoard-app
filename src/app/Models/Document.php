<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

class Document extends Model
{
    use HasFactory;

    /** Documento presente e valido. */
    public const STATO_VERDE = 'verde';
    /** Documento presente ma scaduto. */
    public const STATO_ARANCIONE = 'arancione';
    /** Documento obbligatorio mancante. */
    public const STATO_ROSSO = 'rosso';
    /** Documento non obbligatorio e non caricato (nessun allarme). */
    public const STATO_GRIGIO = 'grigio';

    protected $fillable = [
        'document_type_id',
        'titolo',
        'documentable_type',
        'documentable_id',
        'cantiere_id',
        'file_path',
        'nome_file',
        'mime_type',
        'dimensione',
        'data_scadenza',
        'note',
    ];

    protected $casts = [
        'data_scadenza' => 'date',
        'dimensione' => 'integer',
    ];

    protected $appends = ['scaduto', 'stato'];

    public function documentType(): BelongsTo
    {
        return $this->belongsTo(DocumentType::class);
    }

    public function documentable(): MorphTo
    {
        return $this->morphTo();
    }

    public function cantiere(): BelongsTo
    {
        return $this->belongsTo(Cantiere::class);
    }

    public function getScadutoAttribute(): bool
    {
        return $this->data_scadenza !== null
            && $this->data_scadenza->lt(Carbon::today());
    }

    /**
     * Stato del singolo documento caricato (verde se valido, arancione se scaduto).
     */
    public function getStatoAttribute(): string
    {
        return $this->scaduto ? self::STATO_ARANCIONE : self::STATO_VERDE;
    }

    /**
     * Calcola lo stato di una "casella" della checklist a partire dal tipo di
     * documento richiesto e dall'eventuale documento caricato.
     */
    public static function statoPerTipo(DocumentType $tipo, ?Document $documento): string
    {
        if ($documento) {
            return $documento->stato;
        }

        return $tipo->obbligatorio ? self::STATO_ROSSO : self::STATO_GRIGIO;
    }
}
