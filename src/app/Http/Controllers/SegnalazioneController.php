<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use App\Models\Segnalazione;
use App\Services\SegnalazioniRedmine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Le segnalazioni (modulo segnalazioni): si scrivono qui e si gestiscono in
 * Redmine. Vedi SegnalazioniRedmine per il resto del giro.
 *
 * Chi le vede: ognuno le proprie; l'amministratore tutte quelle del suo
 * studio, perché due colleghi che segnalano la stessa cosa è una cosa che
 * vuole sapere — e perché quando uno se ne va, le sue restano da seguire.
 */
class SegnalazioneController extends Controller
{
    public function __construct(private readonly SegnalazioniRedmine $redmine) {}

    public function index(Request $request): JsonResponse
    {
        $utente = $request->user();

        $segnalazioni = Segnalazione::query()
            // Esplicito e non affidato allo scope: il superadmin lo attraversa,
            // e qui vedrebbe le segnalazioni di tutti gli studi mescolate. Le
            // gestisce in Redmine, dove ci sono già tutte.
            ->where('organization_id', $utente->organization_id)
            ->when(! $utente->amministra(), fn ($q) => $q->where('user_id', $utente->id))
            ->with('autore:id,name')
            ->latest()
            ->limit(300)
            ->get();

        return response()->json([
            'segnalazioni' => $segnalazioni,
            'tipi' => config('segnalazioni.tipi'),
            'stati' => Segnalazione::STATI,
            'di_tutti' => $utente->amministra(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'tipo' => ['required', Rule::in(array_keys(config('segnalazioni.tipi')))],
            'titolo' => ['required', 'string', 'max:200'],
            'descrizione' => ['required', 'string', 'max:20000'],
            'immagine' => ['nullable', 'image', 'max:8192'],
            'contesto' => ['nullable', 'array'],
            'contesto.pagina' => ['nullable', 'string', 'max:500'],
            'contesto.titolo_pagina' => ['nullable', 'string', 'max:200'],
            'contesto.browser' => ['nullable', 'string', 'max:500'],
            'contesto.finestra' => ['nullable', 'string', 'max:40'],
            'contesto.cantiere_id' => ['nullable', 'integer'],
        ]);

        $utente = $request->user();

        // Una segnalazione è di uno studio: un superadmin senza studio passa il
        // controllo del modulo (li ha tutti) e finiva in un 500 sul NOT NULL.
        abort_if($utente->organization_id === null, 422, 'Per segnalare serve uno studio a cui appartenere.');

        $contesto = collect($data['contesto'] ?? [])->only(['pagina', 'titolo_pagina', 'browser', 'finestra'])->filter()->all();
        $contesto['ruolo'] = $utente->ruolo()->etichetta();

        // Il cantiere per nome, e solo se chi segnala lo vede: l'id da solo in
        // Redmine non direbbe niente, e un id qualunque mandato dal browser
        // non deve far uscire il nome di un cantiere altrui.
        if (! empty($data['contesto']['cantiere_id'])) {
            $cantiere = Cantiere::find($data['contesto']['cantiere_id']);
            if ($cantiere?->isVisibleTo($utente)) {
                $contesto['cantiere'] = "{$cantiere->nome} (n. {$cantiere->id})";
            }
        }

        $segnalazione = Segnalazione::create([
            'organization_id' => $utente->organization_id,
            'user_id' => $utente->id,
            'tipo' => $data['tipo'],
            'titolo' => Str::squish($data['titolo']),
            'descrizione' => trim($data['descrizione']),
            'contesto' => $contesto,
            'immagine_path' => $request->file('immagine')?->store('segnalazioni', 'public'),
        ]);

        // Si prova subito, così chi segnala vede «ricevuta» e non «in
        // attesa»; se Redmine non risponde in tempo la segnalazione è comunque
        // salvata, e la manda il comando al giro dopo.
        $this->redmine->invia($segnalazione);

        return response()->json($segnalazione->fresh('autore:id,name'), 201);
    }
}
