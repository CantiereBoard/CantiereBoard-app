<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Le informazioni di base del proprio studio: nome, sito, recapiti.
 *
 * Le legge chiunque ne faccia parte, le cambia un amministratore: come i testi
 * delle mail, sono il modo in cui lo studio si presenta, e il sito è dove
 * porta il suo nome nell'intestazione di ogni mail che parte.
 *
 * Non è la pagina delle organizzazioni del superadmin: quella decide piano,
 * moduli e sospensione di un tenant, questa riguarda solo il proprio, e solo
 * quello che lo studio dice di sé.
 */
class OrganizzazioneProfiloController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $utente = $request->user();
        $organizzazione = $utente->organization;

        abort_if($organizzazione === null, 404, 'Non fai parte di nessuna organizzazione.');

        return response()->json($this->risposta($organizzazione, $utente->amministra()));
    }

    public function update(Request $request): JsonResponse
    {
        $utente = $request->user();

        abort_unless($utente->amministra(), 403, 'Le informazioni dello studio le cambia un amministratore.');

        $organizzazione = $utente->organization;

        abort_if($organizzazione === null, 422, 'Nessuna organizzazione da modificare.');

        // Chi scrive «www.studio.it» intende il sito, non un indirizzo
        // relativo: lo schema lo si aggiunge qui, prima di controllarlo.
        $sito = trim((string) $request->input('sito_web', ''));
        if ($sito !== '' && ! preg_match('#^[a-z][a-z0-9+.-]*://#i', $sito)) {
            $request->merge(['sito_web' => 'https://'.$sito]);
        }

        $dati = $request->validate([
            'nome' => ['required', 'string', 'max:255'],
            'sottotitolo' => ['nullable', 'string', 'max:255'],
            'sito_web' => ['nullable', 'string', 'max:255', 'url:http,https'],
            'email' => ['nullable', 'string', 'max:255', 'email'],
            'telefono' => ['nullable', 'string', 'max:50'],
            'indirizzo' => ['nullable', 'string', 'max:255'],
            'partita_iva' => ['nullable', 'string', 'max:50'],
        ], [
            'sito_web.url' => 'Il sito non sembra un indirizzo web: scrivilo come https://www.studio.it.',
        ]);

        // I campi vuoti non si salvano: un profilo con sole chiavi vuote non
        // deve sembrare compilato a chi lo legge dal database.
        $profilo = collect(Organization::CAMPI_PROFILO)
            ->mapWithKeys(fn (string $campo) => [$campo => trim((string) ($dati[$campo] ?? ''))])
            ->filter(fn (string $valore) => $valore !== '')
            ->all();

        $organizzazione->nome = trim($dati['nome']);
        $organizzazione->impostazioni = array_merge(
            $organizzazione->impostazioni ?? [],
            [Organization::PROFILO => $profilo ?: null],
        );
        $organizzazione->save();

        return response()->json($this->risposta($organizzazione, true));
    }

    /**
     * Il logo dello studio: uno solo, che sostituisce il precedente.
     *
     * Solo PNG e JPEG, perché è quello che sanno disegnare tanto dompdf quanto
     * Gmail e Outlook: un SVG nelle mail resterebbe un riquadro vuoto. Il nome
     * del file cambia a ogni caricamento, così nessuna cache si tiene il logo
     * di prima.
     */
    public function caricaLogo(Request $request): JsonResponse
    {
        $utente = $request->user();

        abort_unless($utente->amministra(), 403, 'Il logo dello studio lo cambia un amministratore.');

        $organizzazione = $utente->organization;

        abort_if($organizzazione === null, 422, 'Nessuna organizzazione da modificare.');

        $request->validate([
            'logo' => ['required', 'file', 'mimetypes:'.implode(',', array_keys(Organization::LOGO_MIME)), 'max:2048'],
        ], [
            'logo.mimetypes' => 'Il logo dev\'essere un\'immagine PNG o JPEG.',
            'logo.max' => 'Il logo non può superare 2 MB.',
        ]);

        $file = $request->file('logo');
        $estensione = Organization::LOGO_MIME[$file->getMimeType()] ?? 'png';

        $percorso = $file->storeAs(
            "organizzazioni/{$organizzazione->id}",
            'logo-'.Str::random(12).'.'.$estensione,
            'public',
        );

        abort_if($percorso === false, 500, 'Non riesco a salvare il logo.');

        $organizzazione->eliminaLogo();
        $organizzazione->impostaChiave(Organization::LOGO, $percorso);

        return response()->json($this->risposta($organizzazione, true));
    }

    public function eliminaLogo(Request $request): JsonResponse
    {
        $utente = $request->user();

        abort_unless($utente->amministra(), 403, 'Il logo dello studio lo cambia un amministratore.');

        $organizzazione = $utente->organization;

        abort_if($organizzazione === null, 422, 'Nessuna organizzazione da modificare.');

        $organizzazione->eliminaLogo();

        return response()->json($this->risposta($organizzazione, true));
    }

    private function risposta(Organization $organizzazione, bool $modificabile): array
    {
        return ['nome' => $organizzazione->nome]
            + $organizzazione->profilo()
            + [
                // Per l'anteprima: dentro alla risposta invece che da un
                // indirizzo a parte, che vorrebbe un'altra rotta autenticata.
                'logo' => $organizzazione->logoDataUri(),
                'modificabile' => $modificabile,
            ];
    }
}
