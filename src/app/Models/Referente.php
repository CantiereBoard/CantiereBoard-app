<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Una persona — o un numero — a cui telefonare per un'impresa, un artigiano o
 * un tecnico.
 *
 * Il nome è facoltativo: il centralino non ce l'ha, ed è un contatto come gli
 * altri.
 */
class Referente extends Model
{
    protected $table = 'referenti';

    protected $fillable = ['nome', 'ruolo', 'telefono', 'ordine'];

    protected $hidden = ['contattabile_type', 'contattabile_id', 'created_at', 'updated_at'];

    public function contattabile(): MorphTo
    {
        return $this->morphTo();
    }
}
