<?php

namespace App\Http\Controllers;

use App\Models\AggiornamentoNota;
use App\Models\Cantiere;
use App\Models\CategoriaNota;
use App\Models\NotaCantiere;
use App\Models\User;
use App\Services\Allegati;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Le note libere di un cantiere.
 *
 * Le vede chiunque veda il cantiere: sono appunti di lavoro condivisi, non
 * privati — chi scrive su una commessa condivisa sa che gli altri leggeranno.
 *
 * **Non c'è la modifica**, di proposito. Una nota è un appunto datato e
 * firmato; poterla riscrivere giorni dopo significherebbe poter far dire a
 * qualcuno una cosa che non ha detto. Chi sbaglia cancella e riscrive, e la
 * data nuova racconta quello che è successo davvero.
 *
 * Non appartiene a nessun modulo: una nota resta leggibile anche a chi ha solo
 * la sicurezza o solo il gantt, come il resto della scheda del cantiere.
 *
 * ## Categoria e allegati
 *
 * Ogni nota ha una categoria — appunto, rilievo, e quelle che lo studio
 * aggiunge — perché la scheda le mostra divise per categoria, e una pila
 * «senza categoria» diventerebbe presto la più alta. Le categorie sono quelle
 * dello studio **del cantiere**, non di chi scrive: per il superadmin le due
 * cose non coincidono.
 *
 * Può portare foto, PDF e altri file, scelti insieme al testo. Con almeno un
 * file il testo può mancare: un rilievo è a volte solo una serie di scatti.
 *
 * ## Data e aggiornamenti
 *
 * La data della nota la sceglie chi scrive — il rilievo di venerdì si ricopia
 * il lunedì — e non può stare nel futuro: una nota racconta cose successe. Il
 * seguito si scrive negli aggiornamenti, ciascuno con la sua data, che come la
 * nota si aggiungono e si eliminano ma non si riscrivono.
 */
class NotaCantiereController extends Controller
{
    public function index(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->visibile($cantiere, $request);

        return response()->json(
            $cantiere->note()->with(['autore:id,name', 'categoria', 'allegati', 'aggiornamenti.autore:id,name'])->get()
                ->map(fn (NotaCantiere $nota) => $this->mostra($nota, $request->user(), $cantiere))
                ->all()
        );
    }

    /**
     * Le categorie fra cui scegliere scrivendo una nota su questo cantiere,
     * nell'ordine in cui lo studio le vuole vedere.
     */
    public function categorie(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->visibile($cantiere, $request);

        return response()->json($this->categorieDi($cantiere)->map(fn (CategoriaNota $c) => $c->perElenco())->values());
    }

    public function store(Request $request, Cantiere $cantiere, Allegati $allegati): JsonResponse
    {
        $this->visibile($cantiere, $request);

        $dati = $request->validate([
            // Il testo può mancare solo se c'è almeno un file.
            'testo' => ['nullable', 'required_without:allegati', 'string', 'max:5000'],
            'data' => ['nullable', 'date', 'before_or_equal:today'],
            'categoria_nota_id' => [
                'required',
                'integer',
                Rule::in($this->categorieDi($cantiere)->pluck('id')->all()),
            ],
            ...Allegati::regole(soloFoto: false),
        ], [
            'testo.required_without' => 'Scrivi qualcosa, o allega almeno un file.',
            'categoria_nota_id.required' => 'Scegli di che nota si tratta.',
            'categoria_nota_id.in' => 'Questa categoria non esiste più: ricarica la pagina.',
            'data.before_or_equal' => 'La data di una nota non può essere nel futuro.',
            ...Allegati::messaggi(),
        ]);

        $scritti = [];

        try {
            // Nota e file insieme o niente: una nota senza le foto per cui la
            // si scriveva vorrebbe dire riscriverla.
            $nota = DB::transaction(function () use ($request, $cantiere, $dati, $allegati, &$scritti) {
                $nota = $cantiere->note()->create([
                    'user_id' => $request->user()->id,
                    'categoria_nota_id' => $dati['categoria_nota_id'],
                    'testo' => trim((string) ($dati['testo'] ?? '')),
                    // Senza data, oggi: è il caso di chi scrive sul momento.
                    'data' => $dati['data'] ?? today(),
                ]);

                $scritti = $allegati->salva($nota, $request->file('allegati', []), $request->user(), 'note');

                return $nota;
            });
        } catch (Throwable $e) {
            foreach ($scritti as $percorso) {
                Storage::disk('public')->delete($percorso);
            }

            throw $e;
        }

        $nota->setRelation('autore', $request->user());
        $nota->load(['categoria', 'allegati', 'aggiornamenti']);

        return response()->json($this->mostra($nota, $request->user(), $cantiere), 201);
    }

    public function destroy(Request $request, Cantiere $cantiere, NotaCantiere $nota): JsonResponse
    {
        $this->visibile($cantiere, $request);

        // La nota dev'essere di questo cantiere: senza il controllo, l'id di
        // una nota altrui passato a una rotta a cui si ha accesso la
        // cancellerebbe.
        abort_unless($nota->cantiere_id === $cantiere->id, 404);

        abort_unless(
            $this->puoEliminare($nota, $request->user(), $cantiere),
            403,
            'Puoi eliminare solo le note che hai scritto tu.'
        );

        $nota->delete();

        return response()->json(['eliminata' => true]);
    }

    /** Aggiunge un aggiornamento in fondo alla nota. */
    public function aggiorna(Request $request, Cantiere $cantiere, NotaCantiere $nota): JsonResponse
    {
        $this->visibile($cantiere, $request);
        abort_unless($nota->cantiere_id === $cantiere->id, 404);

        $dati = $request->validate([
            'testo' => ['required', 'string', 'max:5000'],
            // Un seguito non viene prima di quello che segue.
            'data' => ['nullable', 'date', 'before_or_equal:today', 'after_or_equal:'.$nota->data->toDateString()],
        ], [
            'testo.required' => 'Scrivi che cosa è cambiato.',
            'data.before_or_equal' => 'La data di un aggiornamento non può essere nel futuro.',
            'data.after_or_equal' => 'Un aggiornamento non può venire prima della nota, che è del '.$nota->data->format('d/m/Y').'.',
        ]);

        $aggiornamento = $nota->aggiornamenti()->create([
            'user_id' => $request->user()->id,
            'testo' => trim($dati['testo']),
            'data' => $dati['data'] ?? today(),
        ]);

        $aggiornamento->setRelation('autore', $request->user());

        return response()->json($this->mostraAggiornamento($aggiornamento, $request->user(), $cantiere), 201);
    }

    public function eliminaAggiornamento(
        Request $request,
        Cantiere $cantiere,
        NotaCantiere $nota,
        AggiornamentoNota $aggiornamento,
    ): JsonResponse {
        $this->visibile($cantiere, $request);
        abort_unless($nota->cantiere_id === $cantiere->id, 404);
        abort_unless($aggiornamento->nota_cantiere_id === $nota->id, 404);

        abort_unless(
            $this->puoEliminare($aggiornamento, $request->user(), $cantiere),
            403,
            'Puoi eliminare solo gli aggiornamenti che hai scritto tu.'
        );

        $aggiornamento->delete();

        return response()->json(['eliminato' => true]);
    }

    /** Le categorie dello studio del cantiere. */
    private function categorieDi(Cantiere $cantiere)
    {
        return CategoriaNota::withoutGlobalScopes()
            ->where('organization_id', $cantiere->organization_id)
            ->orderBy('ordine')
            ->orderBy('nome')
            ->get();
    }

    private function visibile(Cantiere $cantiere, Request $request): void
    {
        abort_unless($cantiere->isVisibleTo($request->user()), 403, 'Cantiere non accessibile.');
    }

    /**
     * Chi cancella: l'autore, oppure chi comanda sul cantiere.
     *
     * Il secondo caso serve alle note di un collaboratore che se n'è andato e a
     * quelle di chi è stato eliminato dal sistema, che resterebbero lì senza
     * firma e senza nessuno che possa toglierle.
     */
    private function puoEliminare(NotaCantiere|AggiornamentoNota $nota, User $utente, Cantiere $cantiere): bool
    {
        return $nota->user_id === $utente->id
            || $cantiere->isOwner($utente)
            || $cantiere->amministrataDa($utente);
    }

    /** @return array<string, mixed> */
    private function mostra(NotaCantiere $nota, User $utente, Cantiere $cantiere): array
    {
        return [
            'id' => $nota->id,
            'testo' => $nota->testo,
            'categoria' => $nota->categoria?->perElenco(),
            'allegati' => Allegati::perElenco($nota),
            'autore' => $nota->autore?->name,
            'mia' => $nota->user_id === $utente->id,
            'data' => $nota->data?->toDateString(),
            'creata_il' => $nota->created_at?->toIso8601String(),
            'eliminabile' => $this->puoEliminare($nota, $utente, $cantiere),
            'aggiornamenti' => $nota->aggiornamenti
                ->map(fn (AggiornamentoNota $a) => $this->mostraAggiornamento($a, $utente, $cantiere))
                ->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function mostraAggiornamento(AggiornamentoNota $aggiornamento, User $utente, Cantiere $cantiere): array
    {
        return [
            'id' => $aggiornamento->id,
            'testo' => $aggiornamento->testo,
            'data' => $aggiornamento->data?->toDateString(),
            'autore' => $aggiornamento->autore?->name,
            'scritto_il' => $aggiornamento->created_at?->toIso8601String(),
            'eliminabile' => $this->puoEliminare($aggiornamento, $utente, $cantiere),
        ];
    }
}
