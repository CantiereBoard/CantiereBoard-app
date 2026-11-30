<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

/**
 * I canali della pagina «Sostieni il progetto».
 *
 * Arrivano dalla configurazione e non sono scritti nella pagina perché un
 * indirizzo di donazione cambia — un account nuovo, un servizio che chiude — e
 * cambiarlo deve voler dire toccare `.env` o `config/sostegno.php`, non
 * ricompilare il frontend.
 *
 * Senza login: la pagina si può linkare dal README o dal sito, e la legge
 * anche chi il programma non lo usa ancora.
 */
class SostegnoController extends Controller
{
    /** Come si costruisce l'indirizzo di ogni canale partendo dal nome utente. */
    private const INDIRIZZI = [
        'kofi' => 'https://ko-fi.com/%s',
        'liberapay' => 'https://liberapay.com/%s/donate',
        'github' => 'https://github.com/sponsors/%s',
        'paypal' => 'https://www.paypal.com/paypalme/%s',
    ];

    public function __invoke(): JsonResponse
    {
        $canali = [];

        foreach (self::INDIRIZZI as $chiave => $schema) {
            $url = self::indirizzo((string) config("sostegno.canali.{$chiave}", ''), $schema);

            if ($url !== null) {
                $canali[] = ['chiave' => $chiave, 'url' => $url];
            }
        }

        $iban = preg_replace('/\s+/', '', (string) config('sostegno.bonifico.iban', ''));

        return response()->json([
            'canali' => $canali,
            'bonifico' => $iban === '' ? null : [
                // Raggruppato a quattro come si stampa: si legge e si ricopia
                // senza perdere il segno.
                'iban' => trim(chunk_split(strtoupper($iban), 4, ' ')),
                'intestatario' => trim((string) config('sostegno.bonifico.intestatario', '')) ?: null,
                'causale' => trim((string) config('sostegno.bonifico.causale', '')) ?: null,
            ],
        ]);
    }

    /** Se qualcuno ha un modo per donare: decide se mostrare la voce di menu. */
    public static function attivo(): bool
    {
        // Con la stessa regola della pagina: un valore che la pagina scarta
        // non deve accendere una voce di menu che porta al vuoto.
        foreach (self::INDIRIZZI as $chiave => $schema) {
            if (self::indirizzo((string) config("sostegno.canali.{$chiave}", ''), $schema) !== null) {
                return true;
            }
        }

        return trim((string) config('sostegno.bonifico.iban', '')) !== '';
    }

    /**
     * Il nome utente diventa un indirizzo; un indirizzo completo resta com'è,
     * purché sia https. Un `javascript:` scritto per sbaglio in `.env` non deve
     * diventare un collegamento cliccabile.
     */
    private static function indirizzo(string $valore, string $schema): ?string
    {
        $valore = trim($valore);

        if ($valore === '') return null;

        if (preg_match('#^https://#i', $valore)) {
            return filter_var($valore, FILTER_VALIDATE_URL) ? $valore : null;
        }

        $nome = trim($valore, "@/ \t");

        return preg_match('/^[A-Za-z0-9._-]{1,64}$/', $nome) ? sprintf($schema, $nome) : null;
    }
}
