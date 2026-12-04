<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Intestazione;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Come una persona si presenta sui cantieri che sono suoi e non dello studio:
 * nome, sottotitolo, sito e logo.
 *
 * È il gemello personale di `OrganizzazioneProfiloController`, con due
 * differenze volute. Lo cambia **ciascuno per sé**, senza amministratori di
 * mezzo: è la sua firma. E ha meno campi: recapiti e partita IVA dello studio
 * stanno lì per chi li cerca nelle impostazioni, mentre qui conta solo quello
 * che finisce in un'intestazione.
 *
 * Sta sotto `profilo/`, che il middleware di sola lettura lascia passare come
 * le preferenze: chi ha la sola lettura non tocca i dati dello studio, ma il
 * proprio nome sì.
 */
class IntestazionePersonaleController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json($this->risposta($request->user()));
    }

    public function update(Request $request): JsonResponse
    {
        $utente = $request->user();

        // Come per lo studio: «www.studio.it» vuol dire il sito, non un
        // indirizzo relativo.
        $sito = trim((string) $request->input('sito_web', ''));
        if ($sito !== '' && ! preg_match('#^[a-z][a-z0-9+.-]*://#i', $sito)) {
            $request->merge(['sito_web' => 'https://'.$sito]);
        }

        $dati = $request->validate([
            'nome' => ['nullable', 'string', 'max:255'],
            'sottotitolo' => ['nullable', 'string', 'max:255'],
            'sito_web' => ['nullable', 'string', 'max:255', 'url:http,https'],
        ], [
            'sito_web.url' => 'Il sito non sembra un indirizzo web: scrivilo come https://www.studio.it.',
        ]);

        $campi = collect(User::CAMPI_PROFILO_PERSONALE)
            ->mapWithKeys(fn (string $campo) => [$campo => trim((string) ($dati[$campo] ?? ''))])
            ->all();

        // Il nome scritto si salva così com'è, anche se coincide con quello
        // che si ricaverebbe dall'anagrafica: buttarlo via lasciava la casella
        // vuota col segnaposto grigio, e sembrava che il salvataggio non
        // l'avesse preso. Chi vuole restare legato alla scheda svuota la
        // casella.
        $utente->impostaProfiloPersonale($campi);

        return response()->json($this->risposta($utente));
    }

    /**
     * Il logo personale: PNG o JPEG come quello dello studio, e per la stessa
     * ragione (dompdf, Gmail e Outlook). Il nome cambia a ogni caricamento
     * perché nessuna cache si tenga il precedente.
     *
     * Sta sotto `utenti/{id}` e non sotto l'organizzazione: è della persona, e
     * se la persona passa a un altro studio il logo va con lei senza che lo
     * spostamento debba saperlo.
     */
    public function caricaLogo(Request $request): JsonResponse
    {
        $utente = $request->user();

        $request->validate([
            'logo' => ['required', 'file', 'mimetypes:'.implode(',', array_keys(Intestazione::LOGO_MIME)), 'max:2048'],
        ], [
            'logo.mimetypes' => 'Il logo dev\'essere un\'immagine PNG o JPEG.',
            'logo.max' => 'Il logo non può superare 2 MB.',
        ]);

        $file = $request->file('logo');
        $estensione = Intestazione::LOGO_MIME[$file->getMimeType()] ?? 'png';

        $percorso = $file->storeAs(
            "utenti/{$utente->id}",
            'logo-'.Str::random(12).'.'.$estensione,
            'public',
        );

        abort_if($percorso === false, 500, 'Non riesco a salvare il logo.');

        $utente->eliminaLogoPersonale(salva: false);
        $utente->impostaProfiloPersonale(['logo_path' => $percorso]);

        return response()->json($this->risposta($utente));
    }

    public function eliminaLogo(Request $request): JsonResponse
    {
        $utente = $request->user();
        $utente->eliminaLogoPersonale();

        return response()->json($this->risposta($utente));
    }

    private function risposta(User $utente): array
    {
        $salvato = $utente->profilo_personale ?? [];

        return $utente->profiloPersonale() + [
            // Il nome che si userebbe senza scriverne uno: l'interfaccia lo
            // mostra come segnaposto, e capisce se quello in casella è scritto
            // a mano o ricavato.
            'nome_predefinito' => $utente->nomeDaDocumento(),
            'nome_scritto' => trim((string) ($salvato['nome'] ?? '')) !== '',
            'logo' => Intestazione::dataUri($utente->logoPersonalePath()),
        ];
    }
}
