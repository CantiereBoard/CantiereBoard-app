<?php

namespace App\Models;

use App\Services\MiniatureFoto;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Un file attaccato a una nota, a una cosa da fare o a un suo commento, a un
 * punto su una tavola, o direttamente al cantiere (le foto caricate dalla
 * linguetta Foto).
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

    protected $fillable = ['allegabile_type', 'allegabile_id', 'user_id', 'path', 'nome', 'mime', 'dimensione', 'ordine', 'scattata_il', 'etichette', 'appunti'];

    protected $casts = [
        'dimensione' => 'integer',
        'ordine' => 'integer',
        'scattata_il' => 'datetime',
        'etichette' => 'array',
        'appunti' => 'array',
    ];

    /**
     * Gli appunti scritti sopra la foto restano fuori da ogni elenco: sono
     * migliaia di numeri, e si chiedono solo quando la foto si apre (vedi
     * `FotografieController::appunti()`). Gli elenchi dicono solo se ci sono.
     */
    protected $hidden = ['appunti'];

    protected static function booted(): void
    {
        // La miniatura della cronologia è un derivato: se ne va con la foto,
        // comunque la si tolga col modello. Chi cancella in blocco (il
        // cantiere intero) toglie la cartella delle miniature per conto suo.
        static::deleting(function (self $allegato): void {
            MiniatureFoto::elimina($allegato->path, $allegato->cantiere()?->id);
        });
    }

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
            $su instanceof PuntoFoto => $su->cantiere,
            $su instanceof Cantiere => $su,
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
            'etichette' => $this->etichette ?? [],
            'scattata_il' => $this->scattata_il?->toIso8601String(),
            'con_appunti' => self::conAppunti($this->appunti),
        ];
    }

    /** Se sopra una foto c'è scritto qualcosa: un foglio vuoto non conta. */
    public static function conAppunti(?array $appunti): bool
    {
        return ! empty($appunti['elementi']);
    }
}
