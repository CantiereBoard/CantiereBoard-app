<?php

namespace App\Models;

use App\Support\Moduli;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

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
