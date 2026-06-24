<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class AIController extends Controller
{
    /**
     * Migliora la forma del testo di un verbale tramite il modello LLM locale
     * (Ollama). Corregge grammatica, chiarezza e tono senza aggiungere o
     * inventare contenuti.
     */
    public function miglioraVerbale(Request $request): JsonResponse
    {
        $data = $request->validate([
            'testo' => ['required', 'string', 'max:20000'],
        ]);

        $sistema = <<<'PROMPT'
Sei un assistente che migliora la FORMA di verbali di cantiere scritti in italiano.
Il tuo compito: correggere ortografia, grammatica e punteggiatura, migliorare la
chiarezza e rendere il tono professionale e formale, adatto a un documento ufficiale.
Regole ferree:
- NON aggiungere informazioni, fatti, nomi, date o dati non presenti nel testo originale.
- NON inventare nulla e non fare supposizioni.
- Mantieni inalterato il significato e tutti i contenuti.
- Rispondi SOLO con il testo migliorato, senza premesse, commenti, titoli o virgolette.
PROMPT;

        try {
            $resp = Http::timeout(120)
                ->acceptJson()
                ->post(rtrim(config('services.ollama.url'), '/') . '/api/chat', [
                    'model' => config('services.ollama.model'),
                    'stream' => false,
                    'options' => ['temperature' => 0.2],
                    'messages' => [
                        ['role' => 'system', 'content' => $sistema],
                        ['role' => 'user', 'content' => $data['testo']],
                    ],
                ]);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Servizio AI non raggiungibile. Riprova tra poco.'], 503);
        }

        if (! $resp->successful()) {
            return response()->json(['message' => 'Il servizio AI ha restituito un errore.'], 502);
        }

        $testo = trim((string) $resp->json('message.content'));

        if ($testo === '') {
            return response()->json(['message' => 'Il servizio AI non ha prodotto un risultato.'], 502);
        }

        return response()->json(['testo' => $testo]);
    }
}
