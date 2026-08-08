<?php

namespace App\Http\Controllers;

use App\Services\Ntfy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Impostazioni personali dell'utente autenticato.
 *
 * Per ora solo il canale ntfy, che è personale per natura: ognuno riceve le
 * proprie notifiche sul proprio telefono.
 */
class ProfiloController extends Controller
{
    public function __construct(private readonly Ntfy $ntfy) {}

    public function ntfy(Request $request): JsonResponse
    {
        return response()->json($this->statoNtfy($request->user()));
    }

    /**
     * Salva il canale ntfy.
     *
     * Il segreto ha tre stati distinti, e l'API li tiene separati di proposito:
     *
     *  - campo **assente**      → lascia invariato il segreto già salvato
     *                             (permette di cambiare l'URL senza doverlo
     *                             reinserire, dato che non torna mai indietro);
     *  - campo **null o vuoto** → cancella il segreto: il topic torna pubblico;
     *  - campo **valorizzato**  → sostituisce il segreto.
     */
    public function salvaNtfy(Request $request): JsonResponse
    {
        $utente = $request->user();

        $data = $request->validate([
            'ntfy_url' => ['nullable', 'string', 'max:2048'],
            'ntfy_username' => ['nullable', 'string', 'max:255'],
            'ntfy_password' => ['nullable', 'string', 'max:1024'],
        ]);

        $url = $data['ntfy_url'] ?? null;
        $url = ($url === null || trim($url) === '') ? null : trim($url);

        if ($url !== null && ! Ntfy::urlValido($url)) {
            throw ValidationException::withMessages([
                'ntfy_url' => ['Inserisci un indirizzo http o https completo, per esempio https://ntfy.sh/mio-topic.'],
            ]);
        }

        $utente->ntfy_url = $url;
        $utente->ntfy_username = $this->vuotoComeNull($data['ntfy_username'] ?? null);

        if ($request->has('ntfy_password')) {
            $utente->ntfy_password = $this->vuotoComeNull($data['ntfy_password'] ?? null);
        }

        // Senza URL il resto non ha significato: tenerlo salvato lascerebbe
        // credenziali orfane in giro.
        if ($url === null) {
            $utente->ntfy_username = null;
            $utente->ntfy_password = null;
        }

        $utente->save();

        return response()->json($this->statoNtfy($utente));
    }

    /**
     * Invia una notifica di prova sul canale configurato.
     *
     * È l'unico modo onesto di dire all'utente se le credenziali funzionano:
     * un topic protetto accetta la configurazione e fallisce solo al primo
     * invio reale, che senza questa prova arriverebbe di notte con un
     * promemoria vero.
     */
    public function provaNtfy(Request $request): JsonResponse
    {
        $utente = $request->user();

        if (! Ntfy::urlValido($utente->ntfy_url)) {
            throw ValidationException::withMessages([
                'ntfy_url' => ['Configura prima un indirizzo ntfy valido.'],
            ]);
        }

        $riuscito = $this->ntfy->invia(
            url: $utente->ntfy_url,
            titolo: config('app.name').' — prova',
            messaggio: "Se leggi questo messaggio il canale ntfy funziona.\nRiceverai qui i promemoria delle lavorazioni.",
            link: rtrim((string) config('app.url'), '/') ?: null,
            username: $utente->ntfy_username,
            password: $utente->ntfy_password,
        );

        return response()->json([
            'riuscito' => $riuscito,
            'messaggio' => $riuscito
                ? 'Notifica di prova inviata: controlla il tuo dispositivo.'
                : "Invio non riuscito. Verifica l'indirizzo e, se il topic è protetto, utente e password oppure il token.",
        ], $riuscito ? 200 : 422);
    }

    /** Lo stato del canale, senza mai restituire il segreto. */
    private function statoNtfy($utente): array
    {
        $haPassword = $utente->ntfy_password !== null && $utente->ntfy_password !== '';

        return [
            'ntfy_url' => $utente->ntfy_url,
            'ntfy_username' => $utente->ntfy_username,
            // Il segreto non torna indietro: l'interfaccia mostra solo se c'è.
            'ha_password' => $haPassword,
            // 'nessuno' | 'pubblico' | 'utente-password' | 'token'
            'modalita' => Ntfy::modalita($utente->ntfy_url, $utente->ntfy_username, $haPassword),
        ];
    }

    private function vuotoComeNull(?string $valore): ?string
    {
        return ($valore === null || trim($valore) === '') ? null : $valore;
    }
}
