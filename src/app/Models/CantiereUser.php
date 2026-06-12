<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

class CantiereUser extends Pivot
{
    protected $table = 'cantiere_user';

    protected $casts = [
        'capabilities' => 'array',
    ];
}
