<?php

namespace App\Http\Controllers;

use App\Models\CanaleNotifica;
use App\Notifiche\Messaggio;
use App\Notifiche\Notificatore;
use App\Notifiche\Registro;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * I canali su cui l'utente vuole ricevere le notifiche.
 *
 * Sono personali per natura — ognuno riceve sul proprio telefono — quindi non
 * c'è nulla da condividere e nessun controllo di organizzazione: ogni utente
 * vede e tocca soltanto i propri.
 *
 * ## I segreti
 *
 * Un campo dichiarato `segreto` dal canale **non torna mai al browser**:
 * l'elenco dice solo quali sono impostati. In salvataggio la regola è quella
 * di sempre:
 *
 *  - campo **assente** → lascia invariato il segreto già salvato, così si può
 *    correggere un indirizzo senza reincollare un token illeggibile;
 *  - campo **vuoto**   → cancella il segreto;
 *  - campo **pieno**   → lo sostituisce.
 *
 * L'interfaccia deve usare *una sola* condizione per decidere se mostrare il
 * campo e se spedirlo. Tenerle separate è già costato un bug: il campo si
 * vedeva alla prima configurazione ma non partiva, e il segreto restava vuoto
 * senza che nessuno segnalasse niente.
 */
class CanaliNotificaController extends Controller
{
    public function __construct(
        private readonly Registro $registro,
        private readonly Notificatore $notificatore,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'tipi' => $this->registro->schema(),
            'canali' => $request->user()->canaliNotifica()
                ->orderBy('id')
                ->get()
                ->map(fn (CanaleNotifica $c) => $this->mostra($c))
                ->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $dati = $request->validate([
            'tipo' => ['required', 'string', Rule::in($this->registro->chiavi())],
            'etichetta' => ['nullable', 'string', 'max:80'],
            'attivo' => ['boolean'],
            'configurazione' => ['present', 'array'],
        ]);

        $canale = $this->registro->per($dati['tipo']);

        // Un canale che non ha niente da configurare — l'email, che va sempre
        // all'indirizzo dell'account — non ha nemmeno un modo di distinguersi
        // da un altro uguale: due sarebbero due copie dello stesso messaggio.
        if ($canale->campi() === [] && $request->user()->canaliNotifica()->where('tipo', $dati['tipo'])->exists()) {
            throw ValidationException::withMessages([
                'tipo' => ["Hai già un canale {$canale->nome()}: non ha niente da configurare, quindi un secondo manderebbe solo messaggi doppi."],
            ]);
        }

        $creato = $request->user()->canaliNotifica()->create([
            'tipo' => $dati['tipo'],
            'etichetta' => $this->vuotoComeNull($dati['etichetta'] ?? null),
            'attivo' => $dati['attivo'] ?? true,
            'configurazione' => $canale->valida($dati['configurazione']),
        ]);

        return response()->json($this->mostra($creato), 201);
    }

    public function update(Request $request, CanaleNotifica $canale): JsonResponse
    {
        $this->suo($request, $canale);

        $dati = $request->validate([
            'etichetta' => ['nullable', 'string', 'max:80'],
            'attivo' => ['boolean'],
            'configurazione' => ['sometimes', 'array'],
        ]);

        if ($request->has('etichetta')) {
            $canale->etichetta = $this->vuotoComeNull($dati['etichetta'] ?? null);
        }

        if ($request->has('attivo')) {
            $canale->attivo = $dati['attivo'];
        }

        if ($request->has('configurazione')) {
            $implementazione = $canale->canale();

            if ($implementazione === null) {
                throw ValidationException::withMessages([
                    'tipo' => ["Il canale di tipo '{$canale->tipo}' non è più disponibile."],
                ]);
            }

            $canale->configurazione = $implementazione->valida(
                $this->conSegretiConservati($dati['configurazione'], $canale),
            );

            // La configurazione è cambiata: quello che si sapeva della prova
            // riguardava quella di prima.
            $canale->provato_il = null;
        }

        $canale->save();

        return response()->json($this->mostra($canale));
    }

    public function destroy(Request $request, CanaleNotifica $canale): JsonResponse
    {
        $this->suo($request, $canale);
        $canale->delete();

        return response()->json(['eliminato' => true]);
    }

    /**
     * Invia una notifica di prova su un singolo canale.
     *
     * È l'unico modo onesto di dire all'utente se la configurazione funziona:
     * un servizio esterno accetta qualunque cosa gli si salvi addosso e
     * fallisce solo al primo invio vero, che senza questa prova arriverebbe di
     * notte con un promemoria che serviva davvero.
     */
    public function prova(Request $request, CanaleNotifica $canale): JsonResponse
    {
        $this->suo($request, $canale);

        // È il canale di chi sta chiedendo la prova (`suo()` l'ha appena
        // verificato): dirlo al modello risparmia una query per risalire al
        // destinatario, che serve ai canali indirizzati all'utente.
        $canale->setRelation('user', $request->user());

        $esito = $this->notificatore->inviaSu($canale, new Messaggio(
            titolo: config('app.name').' — prova',
            testo: "Se leggi questo messaggio il canale funziona.\nRiceverai qui i promemoria delle lavorazioni.",
            link: rtrim((string) config('app.url'), '/') ?: null,
        ));

        if ($esito->riuscito) {
            $canale->provato_il = now();
            $canale->save();
        }

        return response()->json([
            'riuscito' => $esito->riuscito,
            'messaggio' => $esito->riuscito
                ? 'Notifica di prova inviata: controlla il tuo dispositivo.'
                : 'Invio non riuscito. '.$esito->errore,
            'canale' => $this->mostra($canale),
        ], $esito->riuscito ? 200 : 422);
    }

    /**
     * Rimette i segreti già salvati dove la richiesta non li ha mandati.
     *
     * @param  array<string, mixed>  $inviata
     * @return array<string, mixed>
     */
    private function conSegretiConservati(array $inviata, CanaleNotifica $canale): array
    {
        $salvata = $canale->configurazione ?? [];

        foreach ($this->registro->segretiDi($canale->canale()) as $chiave) {
            if (! array_key_exists($chiave, $inviata) && array_key_exists($chiave, $salvata)) {
                $inviata[$chiave] = $salvata[$chiave];
            }
        }

        return $inviata;
    }

    /**
     * Il canale come lo vede il browser: la configurazione senza i segreti, e
     * per ognuno di questi solo se è impostato.
     *
     * @return array<string, mixed>
     */
    private function mostra(CanaleNotifica $canale): array
    {
        $implementazione = $canale->canale();
        $configurazione = $canale->configurazione ?? [];
        $segreti = [];

        foreach ($implementazione ? $this->registro->segretiDi($implementazione) : [] as $chiave) {
            $valore = $configurazione[$chiave] ?? null;
            $segreti[$chiave] = $valore !== null && $valore !== '';
            unset($configurazione[$chiave]);
        }

        return [
            'id' => $canale->id,
            'tipo' => $canale->tipo,
            'nome_tipo' => $implementazione?->nome() ?? $canale->tipo,
            'etichetta' => $canale->etichetta,
            'descrizione' => $canale->descrizione(),
            'attivo' => $canale->attivo,
            'provato_il' => $canale->provato_il?->toIso8601String(),
            'configurazione' => $configurazione,
            // chiave => true se un segreto è già salvato. Il valore non esce mai.
            'segreti' => $segreti,
        ];
    }

    /** Un canale è di chi l'ha creato, e di nessun altro. */
    private function suo(Request $request, CanaleNotifica $canale): void
    {
        abort_unless($canale->user_id === $request->user()->id, 403, 'Questo canale non è tuo.');
    }

    private function vuotoComeNull(?string $valore): ?string
    {
        return ($valore === null || trim($valore) === '') ? null : trim($valore);
    }
}
