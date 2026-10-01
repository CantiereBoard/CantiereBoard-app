<?php

namespace App\Http\Controllers;

use App\Models\CanaleNotifica;
use App\Models\User;
use App\Notifiche\Canale;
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
        $utente = $request->user();

        $salvati = $utente->canaliNotifica()
            ->orderBy('id')
            ->get()
            ->map(fn (CanaleNotifica $c) => $this->mostra($c))
            ->all();

        return response()->json([
            'tipi' => $this->registro->schema(),
            // Prima i canali che ci sono sempre, poi quelli aggiunti: l'email
            // è il recapito garantito, e leggerla in cima dice che le altre
            // righe sono aggiunte a quella, non alternative.
            'canali' => array_merge($this->impliciti($utente), $salvati),
        ]);
    }

    /**
     * Le righe dei canali sempre presenti, costruite al volo.
     *
     * Non stanno in `canali_notifica` perché non c'è niente da configurare:
     * non si aggiungono, non si sospendono, non si eliminano. L'interfaccia
     * le riconosce da `implicito` e mostra il solo pulsante di prova.
     *
     * @return array<int, array<string, mixed>>
     */
    private function impliciti(User $utente): array
    {
        $righe = [];

        foreach ($this->registro->impliciti() as $chiave => $canale) {
            $righe[] = [
                'id' => null,
                'tipo' => $chiave,
                'nome_tipo' => $canale->nome(),
                'etichetta' => null,
                // L'indirizzo lo sa solo chi conosce l'utente: il canale, che
                // non ha configurazione, non potrebbe ricavarlo da sé.
                'descrizione' => $canale->descrizione(['indirizzo' => $utente->email]),
                'attivo' => $utente->vuoleCanale($chiave),
                'implicito' => true,
                'provato_il' => null,
                'configurazione' => [],
                'segreti' => [],
            ];
        }

        return $righe;
    }

    /**
     * Accende o spegne un canale sempre presente.
     *
     * Ha una rotta sua, per tipo, perché quei canali **non hanno un id**: non
     * stanno in `canali_notifica`, e la scelta vive nelle preferenze
     * dell'utente. Spegnerlo non lo elimina — resta in elenco, sospeso, e si
     * riaccende da lì.
     */
    public function commutaImplicito(Request $request, string $tipo): JsonResponse
    {
        abort_unless(array_key_exists($tipo, $this->registro->impliciti()), 404);

        $dati = $request->validate(['attivo' => ['required', 'boolean']]);

        $utente = $request->user();
        $utente->impostaCanale($tipo, $dati['attivo']);

        $riga = collect($this->impliciti($utente->fresh()))->firstWhere('tipo', $tipo);

        return response()->json($riga);
    }

    public function store(Request $request): JsonResponse
    {
        $dati = $request->validate([
            // Solo i tipi che si aggiungono: quelli sempre presenti ci sono
            // già, e una seconda riga manderebbe tutto in doppia copia.
            'tipo' => ['required', 'string', Rule::in($this->registro->aggiungibili())],
            'etichetta' => ['nullable', 'string', 'max:80'],
            'attivo' => ['boolean'],
            'configurazione' => ['present', 'array'],
        ]);

        $canale = $this->registro->per($dati['tipo']);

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

        $esito = $this->notificatore->inviaSu($canale, $this->messaggioDiProva());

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
     * Prova di un canale sempre presente, che non ha una riga da indirizzare.
     */
    public function provaTipo(Request $request, string $tipo): JsonResponse
    {
        $canale = $this->registro->per($tipo);

        abort_if($canale === null || $canale->modo() !== Canale::DA_ACCOUNT, 404);

        $esito = $this->notificatore->inviaSuTipo($tipo, $request->user(), $this->messaggioDiProva());

        return response()->json([
            'riuscito' => $esito->riuscito,
            'messaggio' => $esito->riuscito
                ? 'Notifica di prova inviata: controlla la tua casella.'
                : 'Invio non riuscito. '.$esito->errore,
        ], $esito->riuscito ? 200 : 422);
    }

    private function messaggioDiProva(): Messaggio
    {
        return new Messaggio(
            titolo: config('app.name').' — prova',
            testo: "Se leggi questo messaggio il canale funziona.\nRiceverai qui i promemoria delle lavorazioni.",
            link: rtrim((string) config('app.url'), '/') ?: null,
        );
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
            'implicito' => false,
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
