<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

/**
 * Il mestiere di un'impresa o di un artigiano: idraulico, elettricista, edile…
 *
 * Sta nella base e non in un modulo: descrive un'anagrafica condivisa, e resta
 * sensata qualunque modulo sia acceso.
 */
class Mansione extends Model
{
    use HasFactory, BelongsToOrganization;

    protected $table = 'mansioni';

    protected $fillable = ['organization_id', 'nome'];

    /**
     * Il nome della tabella pivot è esplicito in tutte le relazioni: senza,
     * Laravel pluralizza 'mansionabile' all'inglese e cerca «mansionabiles».
     */
    public function imprese(): MorphToMany
    {
        return $this->morphedByMany(Impresa::class, 'mansionabile', 'mansionabili')->withTimestamps();
    }

    public function artigiani(): MorphToMany
    {
        return $this->morphedByMany(Artigiano::class, 'mansionabile', 'mansionabili')->withTimestamps();
    }

    /**
     * Quante anagrafiche la usano: serve a dire, prima di eliminarla, che
     * cosa si sta per lasciare senza etichetta.
     */
    public function quantiUtilizzi(): int
    {
        return $this->imprese()->count() + $this->artigiani()->count();
    }
}
