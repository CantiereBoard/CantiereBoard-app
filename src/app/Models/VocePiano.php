<?php

namespace App\Models;

use App\Models\Concerns\FormaDiVoce;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una voce di un piano: una lavorazione del PSC o un intervento del fascicolo.
 *
 * È una COPIA, anche quando viene dalla libreria o dal piano di un altro
 * cantiere: le lavorazioni sono del cantiere e si adattano lì, e correggere la
 * libreria non deve cambiare un piano già consegnato alle imprese.
 */
class VocePiano extends Model
{
    use FormaDiVoce;

    protected $table = 'voci_piano';

    protected $fillable = [
        'piano_sicurezza_id',
        'ordine',
        'nome',
        'descrizione',
        'rischi',
        'altri_rischi',
        'misure',
        'campi',
        'adeguamenti',
        'stima',
        'lavorazione_id',
        'voce_libreria_id',
    ];

    protected $casts = [
        'rischi' => 'array',
        'campi' => 'array',
        // Le schede II-2 di un intervento del fascicolo: vedi la migrazione
        // adeguamenti_del_fascicolo. In ordine di data.
        'adeguamenti' => 'array',
        'ordine' => 'integer',
        'stima' => 'integer',
    ];

    public function piano(): BelongsTo
    {
        return $this->belongsTo(PianoSicurezza::class, 'piano_sicurezza_id');
    }

    public function lavorazione(): BelongsTo
    {
        return $this->belongsTo(Lavorazione::class);
    }

    public function voceLibreria(): BelongsTo
    {
        return $this->belongsTo(VoceLibreria::class);
    }

    /**
     * La stima della voce: quella scritta a mano, o la più alta fra i suoi
     * rischi. La più alta e non la media, perché una lavorazione con un
     * rischio alto è una lavorazione a rischio alto, quanti che siano gli
     * altri.
     */
    public function stimaEffettiva(): ?int
    {
        if ($this->stima !== null) {
            return $this->stima;
        }

        $stime = array_values($this->rischiNoti());

        return $stime === [] ? null : max($stime);
    }
}
