<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/**
 * Una lavorazione: la barra del diagramma, l'evento del calendario.
 *
 * Le date sono facoltative e vincolate ad andare in coppia (il database rifiuta
 * una lavorazione con un solo estremo). Senza date la lavorazione esiste
 * nell'elenco ma non è ancora collocata nel tempo.
 *
 * Il `tipo` distingue una lavorazione da una **milestone**: una data che conta
 * — consegna, collaudo, fine ponteggi — senza durata. Una milestone ha sempre
 * le date, e le ha uguali fra loro.
 */
class Lavorazione extends Model
{
    use HasFactory;

    /** Valori di `tipo`. Finiscono nel database: non vanno cambiati. */
    public const LAVORAZIONE = 'lavorazione';

    public const MILESTONE = 'milestone';

    protected $table = 'lavorazioni';

    protected $fillable = [
        'gantt_id',
        'parent_id',
        'assegnatario_type',
        'assegnatario_id',
        'nome',
        'tipo',
        'data_inizio',
        'data_fine',
        // Le pause dentro la barra, come scostamenti dall'inizio: vedi
        // `interruzioniDate()` e la migrazione che le ha introdotte.
        'interruzioni',
        // Il nome del primo pezzo di una lavorazione interrotta; quelli degli
        // altri stanno nelle pause che li precedono. Vedi `tratti()`.
        'nome_primo_tratto',
        'avanzamento',
        'importo',
        'preventivo_id',
        'note',
        'confermata',
        // Aspetta una decisione — un preventivo, una pratica, il committente —
        // e compare nella dashboard fra le lavorazioni da programmare.
        'da_programmare',
        'ordine',
    ];

    protected $casts = [
        'data_inizio' => 'date',
        'data_fine' => 'date',
        'interruzioni' => 'array',
        'avanzamento' => 'integer',
        // I soldi non passano mai per un float: la somma di qualche centinaio
        // di righe accumulerebbe un errore visibile proprio dove non deve.
        'importo' => 'decimal:2',
        'confermata' => 'boolean',
        'da_programmare' => 'boolean',
        'ordine' => 'integer',
    ];

    /**
     * L'esclusività fra importo e forfait, tenuta qui perché il database non
     * può tenerla.
     *
     * Sarebbe un CHECK — è lì che stanno le altre invarianti delle lavorazioni,
     * perché valgono anche per chi scrive da console. Ma MariaDB rifiuta un
     * CHECK su una colonna che ha una foreign key con `ON DELETE SET NULL`, e
     * fra le due si tiene la foreign key: senza, eliminare un preventivo
     * lascerebbe delle lavorazioni a puntare a un accordo che non esiste più.
     *
     * Un'eccezione e non una correzione silenziosa: decidere qui quale dei due
     * valori buttare via vorrebbe dire scegliere al posto di chi ha scritto il
     * codice, e sbagliare la metà delle volte. Chi arriva da HTTP non ci
     * inciampa — il controller rifiuta la combinazione con una frase leggibile
     * prima di arrivare qui.
     */
    protected static function booted(): void
    {
        static::saving(function (self $lavorazione): void {
            if ($lavorazione->preventivo_id !== null && $lavorazione->importo !== null) {
                throw new LogicException(
                    "La lavorazione «{$lavorazione->nome}» è compresa in un preventivo a forfait "
                    .'e non può avere un importo suo: quei soldi sono già contati nel preventivo.'
                );
            }
        });
    }

    // --- Relazioni ---------------------------------------------------------

    public function gantt(): BelongsTo
    {
        return $this->belongsTo(Gantt::class);
    }

    /**
     * Il preventivo a forfait in cui questa lavorazione è compresa.
     *
     * Alternativo all'importo, mai insieme a lui: o la lavorazione ha un prezzo
     * suo, o è dentro una cifra già pattuita. A far rispettare l'alternativa è
     * il `saving` qui sopra, perché il database non può (vedi la migrazione).
     */
    public function preventivo(): BelongsTo
    {
        return $this->belongsTo(Preventivo::class);
    }

    /** L'impresa o l'artigiano incaricato (alias morph 'impresa' / 'artigiano'). */
    public function assegnatario(): MorphTo
    {
        return $this->morphTo();
    }

    public function padre(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function sottoLavorazioni(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('ordine')->orderBy('id');
    }

    /** Il promemoria impostato su questa lavorazione, se c'è (al massimo uno). */
    public function promemoria(): HasOne
    {
        return $this->hasOne(Promemoria::class);
    }

    /** Lavorazioni da cui questa dipende: non può iniziare prima che finiscano. */
    public function dipendenze(): BelongsToMany
    {
        return $this->belongsToMany(
            self::class,
            'lavorazione_dipendenze',
            'lavorazione_id',
            'dipende_da_id'
        );
    }

    /** Lavorazioni che dipendono da questa e slittano quando si sposta. */
    public function dipendenti(): BelongsToMany
    {
        return $this->belongsToMany(
            self::class,
            'lavorazione_dipendenze',
            'dipende_da_id',
            'lavorazione_id'
        );
    }

    // --- Scope -------------------------------------------------------------

    /** Solo le lavorazioni collocate nel tempo: le uniche disegnabili. */
    public function scopeDatate(Builder $query): Builder
    {
        return $query->whereNotNull('data_inizio')->whereNotNull('data_fine');
    }

    public function scopeRadice(Builder $query): Builder
    {
        return $query->whereNull('parent_id');
    }

    // --- Stato -------------------------------------------------------------

    public function haDate(): bool
    {
        return $this->data_inizio !== null && $this->data_fine !== null;
    }

    public function isSottoLavorazione(): bool
    {
        return $this->parent_id !== null;
    }

    /**
     * Una milestone è un istante, non un intervallo: `data_fine` uguale a
     * `data_inizio`, nessuna durata da tirare, un rombo invece di una barra.
     */
    public function isMilestone(): bool
    {
        return $this->tipo === self::MILESTONE;
    }

    /**
     * Durata in giorni interi, estremi inclusi.
     * Serve allo scheduling, che sposta le lavorazioni conservandone la durata.
     */
    public function durataGiorni(): ?int
    {
        return $this->haDate()
            ? $this->data_inizio->diffInDays($this->data_fine)
            : null;
    }

    // --- Interruzioni ------------------------------------------------------

    /**
     * Le pause, con le date vere.
     *
     * Nel database stanno come scostamenti dal giorno di inizio (`dal`, il
     * primo giorno fermo, e `giorni`, quanti): qui si riportano sul
     * calendario. Una pausa comincia sempre dopo il primo giorno e finisce
     * prima dell'ultimo — una lavorazione che comincia o finisce ferma non è
     * interrotta, ha solo le date sbagliate — e lo garantisce chi le scrive.
     *
     * `nome` è il nome del pezzo con cui il lavoro riprende dopo la pausa.
     *
     * @return list<array{dal: CarbonImmutable, al: CarbonImmutable, nome: ?string}>
     */
    public function interruzioniDate(): array
    {
        if (! $this->haDate() || $this->isMilestone() || empty($this->interruzioni)) {
            return [];
        }

        $inizio = CarbonImmutable::parse($this->data_inizio->toDateString());

        return array_map(fn (array $p) => [
            'dal' => $inizio->addDays((int) $p['dal']),
            'al' => $inizio->addDays((int) $p['dal'] + (int) $p['giorni'] - 1),
            'nome' => self::nomeTratto($p['nome'] ?? null),
        ], $this->interruzioni);
    }

    /** Le pause come le vuole chi le legge: date `Y-m-d`. @return list<array{dal: string, al: string, nome: ?string}> */
    public function interruzioniPerApi(): array
    {
        return array_map(fn (array $p) => [
            'dal' => $p['dal']->toDateString(),
            'al' => $p['al']->toDateString(),
            'nome' => $p['nome'],
        ], $this->interruzioniDate());
    }

    /** Un nome di pezzo ripulito: gli spazi soli non sono un nome. */
    public static function nomeTratto(mixed $nome): ?string
    {
        $nome = is_string($nome) ? trim($nome) : '';

        return $nome === '' ? null : mb_substr($nome, 0, 255);
    }

    /**
     * I pezzi in cui si lavora davvero: la barra meno le pause.
     *
     * Senza interruzioni è un pezzo solo, da inizio a fine, e senza nome: il
     * nome è quello della lavorazione. Con le interruzioni ogni pezzo può
     * averne uno suo — il primo da `nome_primo_tratto`, gli altri dalla pausa
     * che li precede.
     *
     * @return list<array{dal: CarbonImmutable, al: CarbonImmutable, nome: ?string}>
     */
    public function tratti(): array
    {
        if (! $this->haDate()) {
            return [];
        }

        $cursore = CarbonImmutable::parse($this->data_inizio->toDateString());
        $fine = CarbonImmutable::parse($this->data_fine->toDateString());
        $tratti = [];
        $pause = $this->interruzioniDate();
        $nome = $pause === [] ? null : self::nomeTratto($this->nome_primo_tratto);

        foreach ($pause as $pausa) {
            $tratti[] = ['dal' => $cursore, 'al' => $pausa['dal']->subDay(), 'nome' => $nome];
            $cursore = $pausa['al']->addDay();
            $nome = $pausa['nome'];
        }

        $tratti[] = ['dal' => $cursore, 'al' => $fine, 'nome' => $nome];

        return $tratti;
    }

    /** Se quel giorno si lavora: dentro le date e fuori dalle pause. */
    public function lavoraIl(CarbonInterface $giorno): bool
    {
        $data = $giorno->toDateString();

        foreach ($this->tratti() as $tratto) {
            if ($data >= $tratto['dal']->toDateString() && $data <= $tratto['al']->toDateString()) {
                return true;
            }
        }

        return false;
    }

    /** I giorni di lavoro, estremi inclusi, pause escluse. */
    public function giorniLavorati(): ?int
    {
        if (! $this->haDate()) {
            return null;
        }

        return array_sum(array_map(
            fn (array $t) => (int) $t['dal']->diffInDays($t['al']) + 1,
            $this->tratti(),
        ));
    }

    /**
     * Le pause date sul calendario, tradotte in scostamenti da `$inizio`.
     *
     * Ordina, fonde quelle che si toccano o si accavallano — due pause
     * attaccate sono una pausa sola, e tenerle separate disegnerebbe un
     * pezzo di barra largo zero — e **taglia** quello che esce dai margini: il
     * primo e l'ultimo giorno sono sempre di lavoro. Una pausa che dopo il
     * taglio non contiene più niente sparisce.
     *
     * È il punto in cui passano tutte le pause scritte, dal dialogo e dal
     * ridimensionamento di una barra: i controlli stanno qui una volta sola.
     *
     * Il `nome` — del pezzo che riprende dopo la pausa — viaggia con lei. Due
     * pause fuse ingoiano il pezzo che stava fra loro, e resta il nome di
     * quello che viene dopo, cioè della pausa che finisce più tardi — o, se
     * quello non ne ha, il nome del pezzo ingoiato.
     *
     * @param  iterable<array{dal: string|CarbonInterface, al: string|CarbonInterface, nome?: ?string}>  $pause
     * @return list<array{dal: int, giorni: int, nome?: string}>|null
     */
    public static function scostamentiDa(iterable $pause, CarbonInterface $inizio, CarbonInterface $fine): ?array
    {
        $inizio = CarbonImmutable::parse($inizio->toDateString());
        $fine = CarbonImmutable::parse($fine->toDateString());

        $intervalli = [];

        foreach ($pause as $p) {
            $dal = CarbonImmutable::parse(is_string($p['dal']) ? $p['dal'] : $p['dal']->toDateString())->max($inizio->addDay());
            $al = CarbonImmutable::parse(is_string($p['al']) ? $p['al'] : $p['al']->toDateString())->min($fine->subDay());

            if ($al->lt($dal)) {
                continue;
            }

            $intervalli[] = [(int) $inizio->diffInDays($dal), (int) $inizio->diffInDays($al), self::nomeTratto($p['nome'] ?? null)];
        }

        usort($intervalli, fn ($a, $b) => $a[0] <=> $b[0]);

        $fuse = [];

        foreach ($intervalli as [$da, $a, $nome]) {
            $ultimo = count($fuse) - 1;

            if ($ultimo >= 0 && $da <= $fuse[$ultimo][1] + 1) {
                if ($a >= $fuse[$ultimo][1]) {
                    $fuse[$ultimo][1] = $a;
                    $fuse[$ultimo][2] = $nome ?? $fuse[$ultimo][2];
                }
            } else {
                $fuse[] = [$da, $a, $nome];
            }
        }

        return $fuse === []
            ? null
            : array_map(fn ($i) => array_filter(
                ['dal' => $i[0], 'giorni' => $i[1] - $i[0] + 1, 'nome' => $i[2]],
                fn ($v) => $v !== null,
            ), $fuse);
    }
}
