<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Una categoria delle note di cantiere: appunto, rilievo…
 *
 * L'elenco è dell'organizzazione e lo governa un amministratore, come le
 * etichette delle cose da fare: poche voci condivise dividono il taccuino, un
 * elenco che ognuno allunga si riempie di sinonimi. Ogni nota ne ha una, e le
 * note si leggono divise per categoria.
 */
class CategoriaNota extends Model
{
    use BelongsToOrganization;

    /** L'inflector inglese ricaverebbe `categoria_notas`. */
    protected $table = 'categorie_nota';

    protected $fillable = ['organization_id', 'nome', 'icona', 'colore', 'ordine'];

    protected $casts = ['ordine' => 'integer'];

    public function note(): HasMany
    {
        return $this->hasMany(NotaCantiere::class, 'categoria_nota_id');
    }

    /** @return array{id: int, nome: string, icona: ?string, colore: string, ordine: int} */
    public function perElenco(): array
    {
        return $this->only(['id', 'nome', 'icona', 'colore', 'ordine']);
    }
}
