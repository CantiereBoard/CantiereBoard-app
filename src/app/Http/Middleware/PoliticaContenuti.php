<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * La Content Security Policy della pagina che monta l'app.
 *
 * Il token di accesso sta nel browser (localStorage), e uno script che
 * riuscisse a entrare nella pagina, per esempio attraverso un bug che mostra
 * come HTML un testo scritto da qualcuno, potrebbe leggerlo e portarselo via.
 * Questa regola e' la seconda difesa: anche se quel bug ci fosse, il browser
 * eseguirebbe solo gli script serviti da qui e non manderebbe dati altrove.
 *
 * Ogni eccezione ha un motivo, ed e' scritto accanto. Togliendone una si
 * spegne una funzione senza nessun messaggio d'errore a video: prima di
 * stringere qualcosa si prova la funzione nel browser.
 *
 * Gli header che valgono per ogni risposta, file statici compresi
 * (nosniff, frame-ancestors, object-src), li mette gia' nginx.
 */
class PoliticaContenuti
{
    public function handle(Request $request, Closure $next): Response
    {
        $risposta = $next($request);

        $modalita = config('sicurezza.csp');

        if (! in_array($modalita, ['attiva', 'segnalazione'], true)) {
            return $risposta;
        }

        $intestazione = $modalita === 'attiva'
            ? 'Content-Security-Policy'
            : 'Content-Security-Policy-Report-Only';

        $risposta->headers->set($intestazione, $this->regola());

        return $risposta;
    }

    private function regola(): string
    {
        // In sviluppo gli script e gli stili arrivano dal server di Vite, su
        // un'altra porta, e il ricaricamento a caldo passa da un websocket.
        $vite = $this->origineVite();
        $viteWs = $vite ? preg_replace('/^http/', 'ws', $vite) : null;

        // L'istanza Umami, se le statistiche sono accese: lo script si scarica
        // da lì e lì manda le visite. Spente, l'origine è null e sparisce come
        // quella di Vite fuori dallo sviluppo.
        $statistiche = config('statistiche.umami.attive') ? config('statistiche.umami.origine') : null;

        $direttive = [
            'default-src' => ["'self'"],

            // 'wasm-unsafe-eval' lascia compilare WebAssembly e nient'altro:
            // eval() e new Function() restano bloccati. Serve a pdf.js, che
            // decodifica in WebAssembly le immagini JPEG 2000 delle planimetrie.
            'script-src' => ["'self'", "'wasm-unsafe-eval'", $vite, $statistiche],

            // I worker del visualizzatore DWG e di pdf.js sono file serviti da
            // qui; blob: perche' pdf.js, se non riesce a caricare il suo,
            // ne crea uno al volo, e MapLibre crea cosi' i suoi sempre.
            'worker-src' => ["'self'", 'blob:'],

            // 'unsafe-inline' sugli stili e non sugli script: i componenti Vue
            // scrivono centinaia di `style="..."` e Vite in sviluppo inietta i
            // CSS come <style>. Uno stile non esegue codice.
            'style-src' => ["'self'", "'unsafe-inline'", $vite],

            // data: per le miniature e le icone disegnate in CSS, blob: per le
            // foto, i PDF e le anteprime dei file appena scelti, che arrivano
            // dall'API con il token e si mostrano da un URL creato nel browser.
            'img-src' => ["'self'", 'data:', 'blob:', $vite],

            // data: per i caratteri che pdf.js estrae dai PDF.
            'font-src' => ["'self'", 'data:', $vite],

            // blob: e data: perche' pdf.js e il visualizzatore DWG leggono il
            // file gia' scaricato con fetch() da un URL del browser.
            // Le tessere di OpenStreetMap per la mappa su cui si indica dove
            // sta il cantiere (CampoPosizione): MapLibre le scarica con fetch()
            // dai suoi worker, e il browser le chiede solo quando quella mappa
            // si apre.
            'connect-src' => ["'self'", 'blob:', 'data:', 'https://tile.openstreetmap.org', $vite, $viteWs, $statistiche],

            'media-src' => ["'self'", 'blob:'],
            'manifest-src' => ["'self'"],
            'frame-src' => ["'self'", 'blob:'],
            'object-src' => ["'none'"],
            'base-uri' => ["'self'"],
            'form-action' => ["'self'"],
            'frame-ancestors' => ["'self'"],

            'report-uri' => ['/api/csp'],
        ];

        $parti = [];

        foreach ($direttive as $nome => $valori) {
            $parti[] = $nome.' '.implode(' ', array_filter($valori));
        }

        return implode('; ', $parti);
    }

    /** L'indirizzo del server di Vite, solo quando e' acceso (`npm run dev`). */
    private function origineVite(): ?string
    {
        if (! Vite::isRunningHot()) {
            return null;
        }

        $url = trim((string) @file_get_contents(Vite::hotFile()));
        $parti = parse_url($url);

        if (empty($parti['scheme']) || empty($parti['host'])) {
            return null;
        }

        return $parti['scheme'].'://'.$parti['host'].(isset($parti['port']) ? ':'.$parti['port'] : '');
    }
}
