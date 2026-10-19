<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Un file attaccato a una nota, a una cosa da fare o a un suo commento.
 *
 * Sta sul disco `public` come i documenti, e si scarica solo dopo il controllo
 * di accesso al cantiere (vedi `AllegatoController`): una foto di cantiere
 * ritrae persone e stati dei luoghi, e un indirizzo da provare non basta.
 *
 * La riga non ha una foreign key verso chi la porta — è polimorfa — e quindi
 * non se ne va da sola con lui: la toglie `HaAllegati`, file compreso.
 */
class Allegato extends Model
{
    protected $table = 'allegati';

    protected $fillable = ['allegabile_type', 'allegabile_id', 'user_id', 'path', 'nome', 'mime', 'dimensione', 'ordine'];

    protected $casts = [
        'dimensione' => 'integer',
        'ordine' => 'integer',
    ];

    public function allegabile(): MorphTo
    {
        return $this->morphTo();
    }

    public function autore(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Se si può mostrare come foto.
     *
     * Dal tipo e, quando manca — le foto travasate dalle colonne di prima non
     * se lo erano segnato — dall'estensione.
     */
    public function isImmagine(): bool
    {
        if ($this->mime) {
            return str_starts_with($this->mime, 'image/');
        }

        return in_array(strtolower(pathinfo($this->nome ?: $this->path, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'webp', 'gif', 'heic', 'heif'], true);
    }

    /**
     * Il cantiere a cui appartiene, qualunque cosa lo porti: è da lì che si
     * decide chi lo può vedere.
     */
    public function cantiere(): ?Cantiere
    {
        $su = $this->allegabile;

        return match (true) {
            $su instanceof NotaCantiere, $su instanceof CosaDaFare => $su->cantiere,
            $su instanceof CommentoCosaDaFare => $su->cosaDaFare?->cantiere,
            default => null,
        };
    }

    /** Come lo vede l'interfaccia. @return array<string, mixed> */
    public function perElenco(): array
    {
        return [
            'id' => $this->id,
            'nome' => $this->nome,
            'immagine' => $this->isImmagine(),
            'dimensione' => $this->dimensione,
        ];
    }
}
