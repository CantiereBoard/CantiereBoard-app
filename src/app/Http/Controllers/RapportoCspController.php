<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Dove il browser segnala quello che la Content Security Policy ha bloccato
 * (vedi `PoliticaContenuti`).
 *
 * Serve a sapere se la regola spegne una funzione che nessuno aveva provato:
 * la segnalazione arriva anche quando l'utente non vede nessun errore. Nel log
 * si cerca «[csp]».
 *
 * Senza login, perche' il browser la manda da solo e senza token. Il corpo lo
 * scrive chiunque, quindi si tengono pochi campi, corti, e mai l'indirizzo
 * completo della pagina: quello delle pagine pubbliche contiene il token.
 */
class RapportoCspController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $dati = json_decode($request->getContent(), true);
        $rapporto = is_array($dati['csp-report'] ?? null) ? $dati['csp-report'] : null;

        if ($rapporto !== null) {
            Log::warning('[csp] bloccato', [
                'direttiva' => $this->campo($rapporto, 'effective-directive') ?? $this->campo($rapporto, 'violated-directive'),
                'risorsa' => $this->campo($rapporto, 'blocked-uri'),
                'pagina' => $this->pagina($this->campo($rapporto, 'document-uri')),
                'file' => $this->campo($rapporto, 'source-file'),
                'riga' => $this->campo($rapporto, 'line-number'),
                'modalita' => $this->campo($rapporto, 'disposition'),
            ]);
        }

        return response()->noContent();
    }

    private function campo(array $rapporto, string $nome): ?string
    {
        $valore = $rapporto[$nome] ?? null;

        return is_scalar($valore) ? mb_substr((string) $valore, 0, 200) : null;
    }

    /** Il percorso senza i token: `/pub/cantieri/abc123` diventa `/pub/cantieri/…`. */
    private function pagina(?string $url): ?string
    {
        $percorso = $url ? parse_url($url, PHP_URL_PATH) : null;

        if (! is_string($percorso)) {
            return null;
        }

        return preg_replace('#^(/pub/[^/]+)/.*$#', '$1/…', $percorso);
    }
}
