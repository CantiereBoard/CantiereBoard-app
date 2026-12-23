<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una pratica edilizia del cantiere.
 *
 * Al contrario di una nota, si modifica. Una nota è un appunto datato e
 * riscriverla falsificherebbe quello che qualcuno ha detto; una pratica è un
 * dato amministrativo che si completa nel tempo — si deposita, e il numero di
 * protocollo torna dall'ufficio qualche giorno dopo. Impedirne la modifica
 * costringerebbe a cancellare e riscrivere la stessa pratica per aggiungere un
 * numero.
 */
class PraticaEdilizia extends Model
{
    use HasFactory;

    /**
     * L'inflector inglese da "PraticaEdilizia" ricaverebbe `pratica_edilizias`.
     * Come per mansioni, canali e note, il nome italiano va dichiarato.
     */
    protected $table = 'pratiche_edilizie';

    protected $fillable = [
        'cantiere_id',
        'tipo',
        'data',
        'giorni_efficacia',
        'interruzioni',
        'mostra_nel_gantt',
        'protocollo_comune',
        'protocollo_suap',
        'descrizione',
    ];

    protected $casts = [
        'data' => 'date',
        'giorni_efficacia' => 'integer',
        'interruzioni' => 'array',
        'mostra_nel_gantt' => 'boolean',
    ];

    /**
     * Il default della colonna, ripetuto qui perché Eloquent non rilegge la
     * riga dopo l'INSERT: senza, la pratica appena creata risponde
     * `mostra_nel_gantt: null` mentre nel database c'è `false`, e chi legge
     * l'API si trova un booleano che ha tre valori.
     */
    protected $attributes = [
        'mostra_nel_gantt' => false,
    ];

    public function cantiere(): BelongsTo
    {
        return $this->belongsTo(Cantiere::class);
    }

    /**
     * Da quando la pratica è efficace, e in che stato è oggi.
     *
     * Le regole sono quelle dell'ufficio, dette come le dice chi ci lavora:
     *
     * - la pratica diventa efficace `giorni_efficacia` giorni dopo `data`;
     * - ogni interruzione per integrazioni sposta quella data di tanti giorni
     *   quanti ne passano fra la richiesta e l'integrazione;
     * - finché un'interruzione è aperta la data non si sa, perché dipende da
     *   quando arriverà l'integrazione;
     * - se il termine per integrare passa senza integrazione, la pratica
     *   decade. Decade il giorno dopo il termine: il termine stesso è ancora
     *   buono per depositare.
     *
     * Stati: `in_attesa` (efficace da una data futura), `efficace`,
     * `interrotta`, `decaduta`, oppure null per una pratica senza termine né
     * interruzioni, che non ha niente da dire.
     *
     * @return array{data_efficacia: ?string, giorni_sospensione: int, stato: ?string, integrare_entro: ?string}
     */
    public function efficacia(?CarbonInterface $oggi = null): array
    {
        $oggi = CarbonImmutable::parse($oggi ?? today())->startOfDay();
        $sospensione = 0;
        $aperta = null;

        foreach ($this->interruzioni ?? [] as $i) {
            if (empty($i['richiesta_il'])) {
                continue;
            }
            if (empty($i['integrata_il'])) {
                $aperta = $i;

                continue;
            }
            $sospensione += (int) CarbonImmutable::parse($i['richiesta_il'])->diffInDays(CarbonImmutable::parse($i['integrata_il']));
        }

        if ($aperta !== null) {
            $termine = empty($aperta['termine_il']) ? null : CarbonImmutable::parse($aperta['termine_il']);

            return [
                'data_efficacia' => null,
                'giorni_sospensione' => $sospensione,
                'stato' => $termine !== null && $termine->lt($oggi) ? 'decaduta' : 'interrotta',
                'integrare_entro' => $termine?->toDateString(),
            ];
        }

        if ($this->giorni_efficacia === null || $this->data === null) {
            return [
                'data_efficacia' => null,
                'giorni_sospensione' => $sospensione,
                'stato' => null,
                'integrare_entro' => null,
            ];
        }

        $efficace = CarbonImmutable::parse($this->data)->addDays($this->giorni_efficacia + $sospensione);

        return [
            'data_efficacia' => $efficace->toDateString(),
            'giorni_sospensione' => $sospensione,
            'stato' => $efficace->lte($oggi) ? 'efficace' : 'in_attesa',
            'integrare_entro' => null,
        ];
    }
}
