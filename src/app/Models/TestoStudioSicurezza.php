<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

/**
 * Un testo del catalogo riscritto dallo studio: una sezione ricorrente del PSC
 * o del fascicolo («psc.premessa») o le misure di un rischio
 * («rischio.caduta_alto»).
 *
 * C'è una riga solo per i testi che lo studio ha cambiato: gli altri restano
 * quelli del catalogo, e migliorano con lui.
 */
class TestoStudioSicurezza extends Model
{
    use BelongsToOrganization;

    protected $table = 'testi_studio_sicurezza';

    protected $fillable = ['organization_id', 'chiave', 'testo'];
}
