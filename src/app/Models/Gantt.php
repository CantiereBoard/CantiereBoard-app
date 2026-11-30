<?php

namespace App\Models;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Un diagramma di Gantt di un cantiere.
 *
 * Un cantiere può averne più d'uno (fasi, lotti, scenari alternativi); il flag
 * mostra_in_calendario decide quali confluiscono nella vista calendario.
 *
 * Non ha organization_id né condivisione propria: eredita tutto dal cantiere,
 * che è l'entità condivisa. Chi vede il cantiere vede i suoi diagrammi, chi può
 * scrivere sul cantiere può modificarli.
 */
class Gantt extends Model
{
    use HasFactory;

    /** "Gantt" è invariante in italiano: niente pluralizzazione automatica. */
    protected $table = 'gantt';

    /** Date di calendario: il diagramma vive nel tempo reale. */
    public const SCALA_REALE = 'reale';

    /**
     * Giorni relativi: il diagramma parte da "Giorno 1" e non dice quando.
     * Serve al cronoprogramma preliminare e a quello del piano di sicurezza,
     * dove conta la sequenza e non la data.
     */
    public const SCALA_RELATIVA = 'relativa';

    /**
     * Ancora usata quando si crea un diagramma relativo senza indicarne una.
     * È un lunedì, così "Giorno 1" apre la settimana e i raggruppamenti
     * settimanali dell'asse tornano.
     */
    public const ANCORA_PREDEFINITA = '2000-01-03';

    protected $fillable = [
        'cantiere_id',
        'responsabile_id',
        'nome',
        'scala',
        'data_zero',
        'mostra_in_calendario',
        // Se le lavorazioni si possono affidare anche a imprese non ancora
        // scelte, scritte per nome: vedi `ImpresaDaDefinire`.
        'imprese_da_definire',
        'pubblico',
    ];

    protected $casts = [
        'data_zero' => 'date',
        'mostra_in_calendario' => 'boolean',
        'imprese_da_definire' => 'boolean',
        'pubblico' => 'boolean',
    ];

    /**
     * Il token non va mai serializzato per errore: chi lo ottiene accede al
     * feed senza autenticarsi. I controller lo espongono esplicitamente a chi
     * ha i permessi per vederlo.
     */
    protected $hidden = ['token_pubblico'];

    public function cantiere(): BelongsTo
    {
        return $this->belongsTo(Cantiere::class);
    }

    /**
     * Chi risponde di questo programma: chi l'ha creato, finché non lo passa a
     * un altro. Le lavorazioni in ritardo e da programmare finiscono nella sua
     * dashboard e in quella di nessun altro.
     */
    public function responsabile(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsabile_id');
    }

    /**
     * I diagrammi di cui questa persona risponde: i suoi, e quelli rimasti
     * senza responsabile — creati prima che ce ne fosse uno, o di qualcuno che
     * non c'è più — sui cantieri di cui è proprietaria. Un programma senza
     * nessuno che lo guarda è un programma i cui ritardi non vede nessuno.
     */
    public function scopeDiCuiRisponde(Builder $query, User $utente): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where('responsabile_id', $utente->id)
            ->orWhere(fn (Builder $q) => $q
                ->whereNull('responsabile_id')
                ->whereIn('cantiere_id', DB::table('cantiere_user')
                    ->where('user_id', $utente->id)
                    ->where('role', 'owner')
                    ->select('cantiere_id'))));
    }

    public function lavorazioni(): HasMany
    {
        return $this->hasMany(Lavorazione::class)->orderBy('ordine')->orderBy('id');
    }

    // --- Scala temporale ---------------------------------------------------

    public function isRelativa(): bool
    {
        return $this->scala === self::SCALA_RELATIVA;
    }

    /**
     * Se il feed `.ics` ha qualcosa da dire.
     *
     * Un diagramma relativo non può finire in un calendario: le sue date sono
     * un'ancora convenzionale, e mandarle fuori vorrebbe dire spedire a tutti
     * delle date inventate. Si può **pubblicare** lo stesso — la pagina da
     * aprire nel browser conta i giorni dal primo e non ha bisogno di date —
     * ma il calendario resta vuoto finché non si fissa l'inizio.
     */
    public function haCalendario(): bool
    {
        return ! $this->isRelativa();
    }

    /**
     * Fissa la data di apertura del cantiere e converte il piano in date reali.
     *
     * È una traslazione: `data_zero` si sposta sulla data vera e tutte le
     * lavorazioni si spostano della stessa quantità, quindi durate, distanze e
     * sovrapposizioni restano esattamente quelle progettate. Il piano non viene
     * rifatto, viene collocato nel tempo.
     *
     * @return int quante lavorazioni sono state spostate
     */
    public function fissaInizio(CarbonInterface $inizio): int
    {
        $vecchioZero = $this->data_zero ?? Carbon::parse(self::ANCORA_PREDEFINITA);
        // Intero e non float: diffInDays restituisce un float, e uno 0.0
        // finirebbe in un DATE_ADD invece di essere riconosciuto come "niente
        // da spostare".
        $giorni = (int) round($vecchioZero->diffInDays($inizio, false));

        $spostate = 0;

        if ($giorni !== 0) {
            // Query diretta e non $this->lavorazioni(): quella relazione porta
            // con sé un ORDER BY che in un UPDATE non serve.
            $spostate = Lavorazione::where('gantt_id', $this->getKey())
                ->whereNotNull('data_inizio')
                ->update([
                    'data_inizio' => DB::raw("DATE_ADD(data_inizio, INTERVAL {$giorni} DAY)"),
                    'data_fine' => DB::raw("DATE_ADD(data_fine, INTERVAL {$giorni} DAY)"),
                    'updated_at' => now(),
                ]);
        }

        $this->data_zero = $inizio->toDateString();
        $this->scala = self::SCALA_REALE;
        $this->save();

        return $spostate;
    }

    /**
     * Toglie le date di calendario e torna a un cronoprogramma a giorni.
     *
     * È il percorso inverso di `fissaInizio`, e serve quando la data di
     * apertura salta o quando un programma lavori va riusato come modello per
     * un altro cantiere.
     *
     * **Le lavorazioni non si spostano.** Cambia solo il punto da cui si
     * contano: `data_zero` va sul giorno in cui comincia la prima lavorazione,
     * che diventa "Giorno 1". Durate, distanze e sovrapposizioni restano
     * identiche, e rifissare in seguito la stessa data ridà esattamente il
     * piano di partenza.
     *
     * La pubblicazione **resta**: la pagina pubblica continua a funzionare,
     * contando i giorni invece delle date, e chi ha il link non lo perde. Il
     * calendario `.ics` invece si svuota (vedi `haCalendario`): chi l'ha
     * sottoscritto vede sparire gli eventi invece di tenersi delle date che non
     * valgono più, e li ritrova da sé quando l'inizio viene fissato di nuovo.
     *
     * @return bool se era pubblicato, cioè se il calendario si è svuotato
     */
    public function rendiRelativo(): bool
    {
        $primaData = Lavorazione::where('gantt_id', $this->getKey())
            ->whereNotNull('data_inizio')
            ->min('data_inizio');

        // Senza lavorazioni datate non c'è un "Giorno 1" da cui contare:
        // si riparte dall'ancora convenzionale.
        $this->data_zero = $primaData ?? self::ANCORA_PREDEFINITA;
        $this->scala = self::SCALA_RELATIVA;

        $eraPubblicato = (bool) $this->pubblico;

        $this->mostra_in_calendario = false;

        $this->save();

        return $eraPubblicato;
    }

    // --- Duplicazione -----------------------------------------------------

    /**
     * Una copia del programma nello stesso cantiere, con un altro nome.
     *
     * Serve a provare uno scenario alternativo senza toccare quello buono, o a
     * partire dal preliminare per scrivere l'esecutivo. Si copiano le
     * lavorazioni con **tutte le loro colonne** (una colonna aggiunta domani
     * entra da sé, come nelle istantanee), le sotto-lavorazioni sotto i padri
     * nuovi e le dipendenze fra le copie.
     *
     * Non si copia quello che riguarda il mondo fuori dal programma:
     *
     * - **i promemoria**: partirebbero due volte, uno per l'originale e uno per
     *   la copia, alle stesse persone per la stessa lavorazione;
     * - **la pubblicazione**: il link è dell'originale, la copia nasce privata;
     * - **il calendario**: la copia non ci entra, se no ogni lavorazione
     *   comparirebbe due volte nello stesso giorno. La si accende dalle
     *   impostazioni quando la copia diventa quella buona.
     *
     * Ne risponde chi la fa: è suo lo scenario nuovo.
     */
    public function duplica(User $autore, string $nome): self
    {
        return DB::transaction(function () use ($autore, $nome) {
            $copia = self::create([
                'cantiere_id' => $this->cantiere_id,
                'responsabile_id' => $autore->id,
                'nome' => $nome,
                'scala' => $this->scala,
                'data_zero' => $this->data_zero,
                'mostra_in_calendario' => false,
                // Le imprese da definire stanno sul cantiere, quindi le righe
                // copiate puntano alle stesse: basta portare l'interruttore.
                'imprese_da_definire' => $this->imprese_da_definire,
                'pubblico' => false,
            ]);

            $colonne = array_values(array_diff(
                Schema::getColumnListing('lavorazioni'),
                ['id', 'gantt_id', 'parent_id', 'created_at', 'updated_at'],
            ));

            $righe = DB::table('lavorazioni')
                ->where('gantt_id', $this->id)
                // Prima i padri, così quando arriva una figlia il padre nuovo
                // c'è già e ha il suo id.
                ->orderByRaw('parent_id IS NOT NULL')
                ->orderBy('id')
                ->get(array_merge(['id', 'parent_id'], $colonne));

            $adesso = now();
            $nuovi = [];

            foreach ($righe as $riga) {
                $valori = array_intersect_key((array) $riga, array_flip($colonne));

                $nuovi[(int) $riga->id] = DB::table('lavorazioni')->insertGetId($valori + [
                    'gantt_id' => $copia->id,
                    'parent_id' => $riga->parent_id === null ? null : $nuovi[(int) $riga->parent_id],
                    'created_at' => $adesso,
                    'updated_at' => $adesso,
                ]);
            }

            $dipendenze = DB::table('lavorazione_dipendenze')
                ->whereIn('lavorazione_id', array_keys($nuovi) ?: [0])
                ->get()
                ->map(fn ($d) => [
                    'lavorazione_id' => $nuovi[(int) $d->lavorazione_id],
                    'dipende_da_id' => $nuovi[(int) $d->dipende_da_id],
                ])
                ->all();

            if ($dipendenze !== []) {
                DB::table('lavorazione_dipendenze')->insert($dipendenze);
            }

            return $copia;
        });
    }

    // --- Pubblicazione -----------------------------------------------------

    /**
     * Rende il diagramma pubblico, generando il token se non c'è già.
     * Ripubblicare non rigenera il token: i calendari già sottoscritti
     * continuerebbero a puntare a un URL morto.
     */
    public function pubblica(): void
    {
        $this->pubblico = true;
        $this->token_pubblico ??= (string) Str::uuid();
        $this->save();
    }

    /**
     * Revoca la pubblicazione azzerando il token: chi aveva il vecchio link
     * non deve poter rientrare se il diagramma viene ripubblicato.
     */
    public function revocaPubblicazione(): void
    {
        $this->pubblico = false;
        $this->token_pubblico = null;
        $this->save();
    }

    // --- Permessi (delegati al cantiere) -----------------------------------

    /**
     * Il cantiere può risultare null: `gantt` non porta lo scope globale sul
     * tenant (è figlio del cantiere, non una radice), quindi il route-model
     * binding può recuperare un diagramma di un'altra organizzazione. Lo scope
     * su Cantiere lo rende irraggiungibile, e qui la cosa si traduce
     * correttamente in "non visibile" invece che in un errore.
     */
    public function isVisibleTo(User $user): bool
    {
        $cantiere = $this->cantiere;

        // Anche il modulo dev'essere in uso su quel cantiere: è il punto in cui
        // la scelta del proprietario si applica a tutte le rotte del modulo —
        // diagrammi, lavorazioni, dipendenze, promemoria — invece di doverla
        // ripetere su ognuna.
        return $cantiere !== null
            && $cantiere->isVisibleTo($user)
            && $cantiere->usaModulo('gantt');
    }

    /**
     * Se può modificare il diagramma, le sue lavorazioni e i suoi promemoria:
     * vederlo non basta, serve la capacità `pianificazione` sul cantiere.
     */
    public function userCanWrite(User $user): bool
    {
        return $this->isVisibleTo($user)
            && $this->cantiere->puoModificare($user, Cantiere::PIANIFICAZIONE);
    }
}
