<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * Pivot condiviso per le tabelle cantiere_user / impresa_user / artigiano_user.
 * Il nome della tabella è impostato dalla relazione belongsToMany.
 */
class ShareUserPivot extends Pivot
{
    protected $casts = [
        'capabilities' => 'array',
    ];
}
