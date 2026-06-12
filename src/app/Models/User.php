<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'is_admin',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'is_admin' => 'boolean',
    ];

    public function cantieri()
    {
        return $this->belongsToMany(Cantiere::class)->withTimestamps();
    }

    public function imprese()
    {
        return $this->belongsToMany(Impresa::class)->withTimestamps();
    }

    public function artigiani()
    {
        return $this->belongsToMany(Artigiano::class)->withTimestamps();
    }
}
