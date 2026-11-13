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
    ];

    protected $casts = [
        'attiva' => 'boolean',
        'impostazioni' => 'array',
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

    /**
     * Il file del logo dello studio, se ce n'è uno.
     *
     * Oggi non c'è modo di caricarlo e questo metodo risponde sempre `null`:
     * esiste perché il posto dove il logo va a finire sia **uno solo** — le
     * mail lo chiedono già, e il giorno in cui si potrà caricare non ci sarà
     * da andare a cercare chi lo disegna.
     *
     * Il percorso sta fra le impostazioni dell'organizzazione, come il testo
     * delle mail dei verbali, e punta al disco `public` come ogni altro file
     * caricato. Si risponde `null` anche quando il file non c'è più: un logo
     * cancellato dal disco non deve rompere una mail.
     */
    public function logoPath(): ?string
    {
        $percorso = $this->impostazione('logo_path');

        if (! is_string($percorso) || $percorso === '') {
            return null;
        }

        $assoluto = Storage::disk('public')->path($percorso);

        return is_file($assoluto) ? $assoluto : null;
    }

    /** Chiave delle informazioni di base dello studio fra le impostazioni. */
    public const PROFILO = 'profilo';

    /** I campi delle informazioni di base, oltre al nome che ha la sua colonna. */
    public const CAMPI_PROFILO = ['sito_web', 'email', 'telefono', 'indirizzo', 'partita_iva'];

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
