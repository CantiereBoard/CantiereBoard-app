<?php

namespace App\Models;

use App\Services\MiniatureFoto;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * Una foto allegata a un verbale.
 *
 * Porta un **numero** — `ordine` — perché il testo del verbale la richiama così:
 * «il parapetto manca sul lato nord [foto 1]». Nel PDF il richiamo resta scritto
 * dov'è e le foto stanno in fondo, numerate: è come sono fatti i verbali di
 * sopralluogo su carta, e regge anche quando le foto sono dodici.
 *
 * ## Due file per foto
 *
 * L'originale è quello che si è caricato — ridotto, se era più grande di
 * quanto serve (vedi `AlleggerimentoFoto`) — e va restituito così a chi
 * scarica l'archivio del cantiere. `path_stampa` è la copia rimpicciolita che
 * finisce nel PDF: uno scatto da telefono pesa cinque megabyte, e dodici scatti
 * dentro un PDF spedito per mail sono sessanta megabyte che nessun server di
 * posta accetta.
 *
 * Chi cancella una foto deve cancellare **tutti e due** i file.
 */
class FotoVerbale extends Model
{
    use HasFactory;

    /** L'inflector inglese direbbe `foto_verbales`. Il nome italiano va dichiarato. */
    protected $table = 'foto_verbale';

    protected $fillable = ['verbale_id', 'user_id', 'ordine', 'didascalia', 'path', 'nome', 'dimensione', 'path_stampa', 'scattata_il', 'etichette', 'appunti'];

    protected $casts = [
        'scattata_il' => 'datetime',
        'etichette' => 'array',
        'appunti' => 'array',
    ];

    protected static function booted(): void
    {
        // La miniatura della cronologia delle foto se ne va con la foto.
        static::deleting(function (self $foto): void {
            MiniatureFoto::elimina($foto->path, $foto->verbale?->cantiere_id);
        });
    }

    /**
     * I percorsi sul disco non escono dall'API.
     *
     * Non sono un segreto in sé, ma sono la strada per il file, e il file si
     * consegna solo dopo il controllo di accesso: pubblicare il percorso
     * vorrebbe dire invitare a provarlo. Il frontend usa l'id.
     *
     * Gli appunti scritti sopra la foto restano fuori per un'altra ragione:
     * sono pesanti e servono solo a foto aperta. Vedi `Allegato::$hidden`.
     */
    protected $hidden = ['path', 'path_stampa', 'appunti'];

    public function verbale(): BelongsTo
    {
        return $this->belongsTo(Verbale::class);
    }

    /** Chi l'ha caricata. Null se quell'utente è stato eliminato. */
    public function autore(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Il file da mettere nel PDF: la copia rimpicciolita se c'è, altrimenti
     * l'originale.
     *
     * Il ripiego serve perché la copia può mancare — un server senza GD, un
     * formato che non si sa leggere — e un verbale senza le sue foto sarebbe
     * un danno peggiore di un allegato pesante.
     */
    public function perStampa(): string
    {
        return $this->path_stampa ?: $this->path;
    }

    /** Tutti i file di questa foto: è l'elenco da cancellare. */
    public function file(): array
    {
        return array_values(array_filter([$this->path, $this->path_stampa]));
    }

    /**
     * La foto pronta da mettere in un `<img>` del PDF.
     *
     * Base64 dentro il documento e non un percorso sul disco: dompdf carica i
     * file locali solo se glielo si concede, e un PDF che dipende da dove sta
     * il disco è un PDF che un domani si genera senza le sue foto e senza
     * dirlo. Vedi anche `pdf/appunti-disegno.blade.php`, che fa lo stesso.
     */
    public function dataUri(): ?string
    {
        $disco = Storage::disk('public');
        $percorso = $this->perStampa();

        if (! $disco->exists($percorso)) {
            return null;
        }

        $dati = $disco->get($percorso);
        $tipo = $disco->mimeType($percorso) ?: 'image/jpeg';

        return 'data:'.$tipo.';base64,'.base64_encode($dati);
    }

    /**
     * Quanto larga stamparla, in millimetri, perché stia nella sua cassa.
     *
     * Serve una misura e non un `max-width` in CSS: una foto verticale da
     * telefono, larga quanto mezza pagina, sarebbe alta il doppio della pagina
     * — «non a pagina intera» vuol dire anche questo. Si guarda quindi la
     * proporzione vera e si stringe finché ci sta anche in altezza.
     *
     * Il ripiego è la larghezza piena della cassa: succede solo se le
     * dimensioni non si riescono a leggere, e una foto un po' troppo alta è
     * meglio di una foto che non c'è.
     */
    public function larghezzaInPagina(float $cassaLarga = 82.0, float $cassaAlta = 62.0): float
    {
        $disco = Storage::disk('public');
        $percorso = $this->perStampa();

        if (! $disco->exists($percorso)) {
            return $cassaLarga;
        }

        $misure = @getimagesizefromstring($disco->get($percorso));

        if ($misure === false || empty($misure[0]) || empty($misure[1])) {
            return $cassaLarga;
        }

        [$larghezza, $altezza] = $misure;

        return round(min($cassaLarga, $cassaAlta * ($larghezza / $altezza)), 1);
    }
}
