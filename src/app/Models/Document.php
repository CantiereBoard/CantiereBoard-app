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

    /**
     * Gli stati di una casella della checklist.
     *
     * ## Perché si chiamano come quello che vogliono dire
     *
     * Prima si chiamavano come il colore — `verde`, `arancione` — e il colore
     * era la cosa che poteva cambiare: infatti è cambiata. Un nome che dice il
     * significato sopravvive a una scelta grafica, e soprattutto rende
     * impossibile il malinteso che ha reso necessaria questa riscrittura, cioè
     * leggere «arancione» e pensare «in scadenza» quando voleva dire
     * «scaduto».
     *
     * ## Perché «in scadenza» non c'era e serviva
     *
     * La dashboard personale segnala da sempre i documenti che scadono entro
     * trenta giorni; la checklist del cantiere invece li dava per **validi**
     * fino al giorno in cui scadevano, e solo dopo li segnava. Le due schermate
     * dicevano quindi cose diverse sullo stesso DURC, e chi guardava i puntini
     * del cantiere non trovava quello che la dashboard gli aveva annunciato.
     */
    public const STATO_VALIDO = 'valido';

    /** Presente, non ancora scaduto, ma ci manca poco: vedi GIORNI_PREAVVISO. */
    public const STATO_IN_SCADENZA = 'in_scadenza';

    /** Presente ma con la data ormai passata. */
    public const STATO_SCADUTO = 'scaduto';

    /** Obbligatorio e mai caricato. */
    public const STATO_MANCANTE = 'mancante';

    /** Non obbligatorio e non caricato: nessun allarme. */
    public const STATO_FACOLTATIVO = 'facoltativo';

    /**
     * Quanti giorni prima un documento si considera in scadenza.
     *
     * Sta qui e non nella dashboard perché adesso lo usano in due — la
     * dashboard personale per il suo riquadro, la checklist per il colore del
     * puntino — e due numeri uguali scritti in due file diventano diversi al
     * primo ripensamento. È esattamente il modo in cui le due schermate erano
     * finite a non dire la stessa cosa.
     */
    public const GIORNI_PREAVVISO = 30;

    protected $fillable = [
        'document_type_id',
        'titolo',
        'documentable_type',
        'documentable_id',
        'cantiere_id',
        // Chi l'ha caricato: conta per il suo spazio (vedi `SpazioOccupato`).
        // Nullo per i documenti di prima, e per chi è stato eliminato.
        'user_id',
        'file_path',
        'nome_file',
        'mime_type',
        'dimensione',
        'data_scadenza',
        'note',
    ];

    /**
     * Il percorso del file non esce dall'API, come per i disegni: il file si
     * scarica da `documents/{id}/download`, che controlla chi lo chiede.
     *
     * Il testo estratto nemmeno: serve alla ricerca della pagina pubblica, e
     * negli elenchi sarebbero megabyte che nessuno legge.
     */
    protected $hidden = ['file_path', 'testo'];

    protected $casts = [
        'data_scadenza' => 'date',
        'dimensione' => 'integer',
    ];

    protected $appends = ['scaduto', 'in_scadenza', 'stato'];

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
     * Se la scadenza è vicina: entro `GIORNI_PREAVVISO`, e non ancora passata.
     *
     * Un documento senza scadenza non è mai in scadenza: certi documenti non ne
     * hanno una, e trattarli come eterni è proprio quello che sono.
     */
    public function getInScadenzaAttribute(): bool
    {
        return $this->data_scadenza !== null
            && ! $this->scaduto
            && $this->data_scadenza->lte(Carbon::today()->addDays(self::GIORNI_PREAVVISO));
    }

    /** Lo stato del singolo documento caricato. */
    public function getStatoAttribute(): string
    {
        if ($this->scaduto) {
            return self::STATO_SCADUTO;
        }

        return $this->in_scadenza ? self::STATO_IN_SCADENZA : self::STATO_VALIDO;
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

        return $tipo->obbligatorio ? self::STATO_MANCANTE : self::STATO_FACOLTATIVO;
    }
}
