<?php

namespace App\Http\Controllers;

use App\Mail\VerbaleInviato;
use App\Models\Cantiere;
use App\Models\Verbale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;

class VerbaleController extends Controller
{
    public function index(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        $verbali = $cantiere->verbali()
            ->with(['impresePresenti', 'artigianiPresenti', 'creatore:id,name'])
            ->orderByDesc('data_verbale')
            ->orderByDesc('id')
            ->get();

        return response()->json($verbali);
    }

    public function store(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        $data = $this->validateData($request, $cantiere);

        $verbale = new Verbale([
            'cantiere_id' => $cantiere->id,
            'created_by' => $request->user()->id,
            'stato' => 'bozza',
        ]);
        $this->applica($verbale, $data);

        return response()->json($this->conRelazioni($verbale), 201);
    }

    public function update(Request $request, Verbale $verbale): JsonResponse
    {
        $this->ensureVisible($verbale->cantiere, $request);
        abort_if($verbale->isInviato(), 422, 'Un verbale inviato non è più modificabile.');

        $data = $this->validateData($request, $verbale->cantiere);
        $this->applica($verbale, $data);

        return response()->json($this->conRelazioni($verbale));
    }

    public function destroy(Request $request, Verbale $verbale): JsonResponse
    {
        $this->ensureVisible($verbale->cantiere, $request);

        $verbale->delete();

        return response()->json(null, 204);
    }

    /**
     * Salva (se necessario) e invia il verbale: una volta inviato diventa
     * immodificabile. L'email con il PDF allegato va a committente, direttore
     * lavori, imprese presenti ed eventuali indirizzi aggiuntivi.
     */
    public function invia(Request $request, Verbale $verbale): JsonResponse
    {
        $this->ensureVisible($verbale->cantiere, $request);
        abort_if($verbale->isInviato(), 422, 'Il verbale è già stato inviato.');

        // L'invio implica il salvataggio automatico dei dati correnti.
        $data = $this->validateData($request, $verbale->cantiere);
        $this->applica($verbale, $data);

        $verbale->load(['cantiere', 'impresePresenti', 'artigianiPresenti', 'creatore']);

        $destinatari = $this->destinatari($verbale);

        foreach ($destinatari as $indirizzo) {
            Mail::to($indirizzo)->send(new VerbaleInviato($verbale));
        }

        $verbale->update([
            'stato' => 'inviato',
            'inviato_at' => now(),
            'destinatari' => $destinatari,
        ]);

        return response()->json($this->conRelazioni($verbale));
    }

    /**
     * Costruisce la lista (unica, valida) dei destinatari del verbale.
     *
     * Committente, direttore lavori e **CSE**, più le imprese presenti e gli
     * indirizzi aggiunti a mano su quel verbale.
     *
     * Il CSE c'è perché il verbale racconta cosa è successo in cantiere, ed è
     * esattamente la materia di cui il coordinatore per l'esecuzione risponde:
     * saperlo dopo, o non saperlo, è il modo in cui le cose si perdono. Il
     * **CSP no**: il suo lavoro finisce con il piano, e riempirgli la casella
     * di verbali quotidiani lo abituerebbe a non leggerli. Se in un caso serve,
     * si aggiunge a mano fra gli indirizzi extra — che esistono per questo.
     */
    protected function destinatari(Verbale $verbale): array
    {
        $cantiere = $verbale->cantiere;

        $indirizzi = array_merge(
            [$cantiere->committente_email, $cantiere->direttore_lavori_email, $cantiere->cse_email],
            $verbale->impresePresenti->pluck('email')->all(),
            $verbale->email_extra ?? [],
        );

        return array_values(array_unique(array_filter(
            array_map('trim', $indirizzi),
            fn ($mail) => $mail && filter_var($mail, FILTER_VALIDATE_EMAIL),
        )));
    }

    protected function applica(Verbale $verbale, array $data): void
    {
        $verbale->fill([
            'titolo' => $data['titolo'] ?? null,
            'data_verbale' => $data['data_verbale'],
            'contenuto' => $data['contenuto'] ?? null,
            'tags' => $data['tags'] ?? [],
            'email_extra' => $data['email_extra'] ?? [],
        ])->save();

        $verbale->impresePresenti()->sync($data['imprese_presenti'] ?? []);
        $verbale->artigianiPresenti()->sync($data['artigiani_presenti'] ?? []);
    }

    protected function conRelazioni(Verbale $verbale): Verbale
    {
        return $verbale->fresh(['impresePresenti', 'artigianiPresenti', 'creatore:id,name']);
    }

    protected function validateData(Request $request, Cantiere $cantiere): array
    {
        $impreseIds = $cantiere->imprese()->pluck('imprese.id')->all();
        $artigianiIds = $cantiere->artigiani()->pluck('artigiani.id')->all();

        return $request->validate([
            'titolo' => ['nullable', 'string', 'max:255'],
            'data_verbale' => ['required', 'date'],
            'contenuto' => ['nullable', 'string'],
            'tags' => ['nullable', 'array'],
            'tags.*' => ['string', 'max:50'],
            'email_extra' => ['nullable', 'array'],
            'email_extra.*' => ['email'],
            'imprese_presenti' => ['nullable', 'array'],
            'imprese_presenti.*' => [Rule::in($impreseIds)],
            'artigiani_presenti' => ['nullable', 'array'],
            'artigiani_presenti.*' => [Rule::in($artigianiIds)],
        ]);
    }

    protected function ensureVisible(Cantiere $cantiere, Request $request): void
    {
        abort_unless($cantiere->isVisibleTo($request->user()), 403, 'Cantiere non accessibile.');
        abort_unless($cantiere->usaModulo('sicurezza'), 403, 'La sicurezza non è in uso su questo cantiere.');
    }
}
