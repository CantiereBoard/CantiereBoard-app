<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * L'esito di una verifica ricorrente in un verbale di sopralluogo.
 *
 * Il testo della verifica è una **copia**, come per i punti ripresi dalle note:
 * correggere o togliere una verifica dall'elenco del cantiere non deve cambiare
 * quello che dice un verbale già inviato. Esito e commento sono tutti e due
 * facoltativi; una riga senza nessuno dei due non si salva.
 */
class EsitoVerifica extends Model
{
    protected $table = 'esiti_verifiche_verbale';

    public const POSITIVO = 'positivo';

    public const NEGATIVO = 'negativo';

    public const ESITI = [self::POSITIVO, self::NEGATIVO];

    protected $fillable = ['verbale_id', 'verifica_id', 'ordine', 'descrizione', 'esito', 'commento'];

    protected $casts = ['ordine' => 'integer'];

    public function verbale(): BelongsTo
    {
        return $this->belongsTo(Verbale::class);
    }

    public function verifica(): BelongsTo
    {
        return $this->belongsTo(VerificaCantiere::class, 'verifica_id');
    }
}
