<?php

namespace App\Models;

use App\Models\Concerns\HaAllegati;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un commento su una cosa da fare: com'è andata quel giorno.
 *
 * Si aggiunge e si elimina, non si modifica — come le note del cantiere, e per
 * la stessa ragione: è un appunto datato e firmato, e riscriverlo dopo
 * significherebbe far dire a qualcuno una cosa che non ha detto.
 */
class CommentoCosaDaFare extends Model
{
    use HaAllegati, HasFactory;

    /** L'inflector inglese ne farebbe `commento_cosa_da_fares`. */
    protected $table = 'commenti_cosa_da_fare';

    protected $fillable = ['cosa_da_fare_id', 'user_id', 'testo'];

    public function cosaDaFare(): BelongsTo
    {
        return $this->belongsTo(CosaDaFare::class);
    }

    public function autore(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
