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
    /** Un rapporto vero pesa poche centinaia di byte. */
    private const CORPO_MASSIMO = 8192;

    public function __invoke(Request $request): Response
    {
        // Prima di decodificarlo: nginx lascia passare fino a 55 MB, e senza
        // login chiunque potrebbe farli leggere al PHP trenta volte al minuto.
        if ((int) $request->header('Content-Length') > self::CORPO_MASSIMO
            || strlen($request->getContent()) > self::CORPO_MASSIMO) {
            return response()->noContent();
        }

        $dati = json_decode($request->getContent(), true);
        $rapporto = is_array($dati['csp-report'] ?? null) ? $dati['csp-report'] : null;

        if ($rapporto !== null) {
            Log::warning('[csp] bloccato', [
                'direttiva' => $this->campo($rapporto, 'effective-directive') ?? $this->campo($rapporto, 'violated-directive'),
                'risorsa' => $this->senzaToken($this->campo($rapporto, 'blocked-uri')),
                'pagina' => $this->pagina($this->campo($rapporto, 'document-uri')),
                // Per uno script in linea il file è la pagina stessa, token compreso.
                'file' => $this->senzaToken($this->campo($rapporto, 'source-file')),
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

    /**
     * Un indirizzo con il dominio ma senza query e senza token nel percorso.
     * Quello che non è un indirizzo («inline», «eval») resta com'è.
     */
    private function senzaToken(?string $valore): ?string
    {
        $dominio = $valore ? parse_url($valore, PHP_URL_HOST) : null;

        if (! is_string($dominio)) {
            return $valore;
        }

        return $dominio.($this->pagina($valore) ?? '');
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
