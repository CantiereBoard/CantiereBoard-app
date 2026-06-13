<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Verbale extends Model
{
    use HasFactory;

    protected $table = 'verbali';

    protected $fillable = [
        'cantiere_id',
        'titolo',
        'data_verbale',
        'contenuto',
        'tags',
        'email_extra',
        'destinatari',
        'stato',
        'inviato_at',
        'created_by',
    ];

    protected $casts = [
        'data_verbale' => 'date',
        'tags' => 'array',
        'email_extra' => 'array',
        'destinatari' => 'array',
        'inviato_at' => 'datetime',
    ];

    public function isInviato(): bool
    {
        return $this->stato === 'inviato';
    }

    public function cantiere(): BelongsTo
    {
        return $this->belongsTo(Cantiere::class);
    }

    public function creatore(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function impresePresenti(): BelongsToMany
    {
        return $this->belongsToMany(Impresa::class, 'verbale_impresa');
    }

    public function artigianiPresenti(): BelongsToMany
    {
        return $this->belongsToMany(Artigiano::class, 'verbale_artigiano');
    }
}
