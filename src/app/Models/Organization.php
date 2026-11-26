<?php

namespace App\Models;

use App\Support\Moduli;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Il tenant: il contenitore a cui appartengono utenti e dati.
 *
 * In un'installazione self-hosted ne esiste una sola ("default") e l'utente non
 * la incontra mai; nel SaaS ogni cliente è un'organizzazione, e i moduli che ha
 * diritto di usare dipendono dal suo piano.
 */
class Organization extends Model
{
    use HasFactory;

    protected $fillable = [
        'nome',
        'slug',
        'piano',
        'attiva',
        'impostazioni',
        'quota_spazio',
    ];

    protected $casts = [
        'attiva' => 'boolean',
        'impostazioni' => 'array',
        // In byte; null vuol dire senza limite. Vedi `SpazioOccupato`.
        'quota_spazio' => 'integer',
    ];

    /**
     * Un'impostazione dello studio, con il suo ripiego.
     *
     * Come `User::preferenza()`, ma per le cose che riguardano come lo studio
     * si presenta invece di come una persona lavora: il testo della mail dei
     * verbali, per esempio, che dev'essere lo stesso chiunque prema «invia».
     */
    public function impostazione(string $chiave, mixed $predefinito = null): mixed
    {
        return ($this->impostazioni ?? [])[$chiave] ?? $predefinito;
    }

    /** Dove sta il percorso del logo fra le impostazioni. */
    public const LOGO = 'logo_path';

    /** I formati del logo: quelli che sia dompdf sia i client di posta disegnano. */
    public const LOGO_MIME = ['image/png' => 'png', 'image/jpeg' => 'jpg'];

    /**
     * Il file del logo dello studio, se ce n'è uno.
     *
     * È il posto **unico** da cui passa il logo: le mail e i PDF lo chiedono
     * qui, così chi lo carica non deve sapere chi lo disegna.
     *
     * Il percorso sta fra le impostazioni dell'organizzazione e punta al disco
     * `public` come ogni altro file caricato. Si risponde `null` anche quando
     * il file non c'è più: un logo cancellato dal disco non deve rompere una
     * mail.
     */
    public function logoPath(): ?string
    {
        $percorso = $this->impostazione(self::LOGO);

        if (! is_string($percorso) || $percorso === '') {
            return null;
        }

        $assoluto = Storage::disk('public')->path($percorso);

        return is_file($assoluto) ? $assoluto : null;
    }

    /**
     * Il logo come `data:` URI, per i PDF e per l'anteprima nelle impostazioni.
     *
     * Dentro al documento invece che come percorso: dompdf apre solo i file
     * sotto la sua radice, e un disco montato altrove resterebbe un riquadro
     * vuoto senza che nessuno se ne accorga.
     */
    public function logoDataUri(): ?string
    {
        $file = $this->logoPath();

        if ($file === null) {
            return null;
        }

        $mime = mime_content_type($file) ?: 'image/png';

        return isset(self::LOGO_MIME[$mime])
            ? 'data:'.$mime.';base64,'.base64_encode((string) file_get_contents($file))
            : null;
    }

    /** Toglie il logo: il file dal disco e il percorso dalle impostazioni. */
    public function eliminaLogo(): void
    {
        $percorso = $this->impostazione(self::LOGO);

        if (is_string($percorso) && $percorso !== '') {
            Storage::disk('public')->delete($percorso);
        }

        $this->impostaChiave(self::LOGO, null);
    }

    /**
     * La riga sotto il nome: cosa fa lo studio o chi ne fa parte
     * («Ingegneria e coordinamento della sicurezza»). Accompagna il nome
     * ovunque compaia, come il logo.
     */
    public function sottotitolo(): ?string
    {
        $sottotitolo = $this->profilo()['sottotitolo'];

        return $sottotitolo === '' ? null : $sottotitolo;
    }

    /** Chiave delle informazioni di base dello studio fra le impostazioni. */
    public const PROFILO = 'profilo';

    /** I campi delle informazioni di base, oltre al nome che ha la sua colonna. */
    public const CAMPI_PROFILO = ['sottotitolo', 'sito_web', 'email', 'telefono', 'indirizzo', 'partita_iva'];

    /**
     * Le informazioni di base dello studio: sito, recapiti, partita IVA. Il
     * nome no, quello sta nella sua colonna.
     *
     * Sempre tutte le chiavi, vuote quando mancano: chi le legge non deve
     * chiedersi se una chiave c'è.
     *
     * @return array<string, string>
     */
    public function profilo(): array
    {
        $salvato = $this->impostazione(self::PROFILO, []);
        $salvato = is_array($salvato) ? $salvato : [];

        return collect(self::CAMPI_PROFILO)
            ->mapWithKeys(fn (string $campo) => [$campo => (string) ($salvato[$campo] ?? '')])
            ->all();
    }

    /**
     * Il sito dello studio, se ne ha uno: è dove portano il suo nome e il suo
     * logo nelle mail. Solo http e https, per non mettere in una mail un link
     * che fa altro che aprire una pagina.
     */
    public function sitoWeb(): ?string
    {
        $sito = $this->profilo()['sito_web'];

        return preg_match('#^https?://#i', $sito) ? $sito : null;
    }

    /** Cambia una sola impostazione lasciando le altre dove sono. */
    public function impostaChiave(string $chiave, mixed $valore): void
    {
        $this->impostazioni = array_merge($this->impostazioni ?? [], [$chiave => $valore]);
        $this->save();
    }

    public function utenti(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function cantieri(): HasMany
    {
        return $this->hasMany(Cantiere::class);
    }

    public function imprese(): HasMany
    {
        return $this->hasMany(Impresa::class);
    }

    public function artigiani(): HasMany
    {
        return $this->hasMany(Artigiano::class);
    }

    /**
     * Moduli concessi dal piano dell'organizzazione, esclusi quelli scaduti e
     * quelli che nel frattempo sono spariti dal codice. I moduli core sono
     * sempre inclusi: non dipendono da alcun piano.
     *
     * @return list<string>
     */
    public function moduliAttivi(): array
    {
        $concessi = $this->moduliConcessi()->pluck('module')->all();

        $validi = array_filter($concessi, fn (string $m) => Moduli::esiste($m));

        return array_values(array_unique([...Moduli::chiaviCore(), ...$validi]));
    }

    public function haModulo(string $chiave): bool
    {
        return in_array($chiave, $this->moduliAttivi(), true);
    }

    /** Query sulle righe di module_organization ancora valide. */
    protected function moduliConcessi(): Builder
    {
        return DB::table('module_organization')
            ->where('organization_id', $this->getKey())
            ->where('attivo', true)
            ->where(fn ($q) => $q->whereNull('scade_il')->orWhere('scade_il', '>', now()));
    }
}
