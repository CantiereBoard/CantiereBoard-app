<?php

namespace App\Http\Controllers\Auth;

use App\Enums\Ruolo;
use App\Http\Controllers\Controller;
use App\Mail\AccessoUtente;
use App\Models\User;
use App\Services\NuovaOrganizzazione;
use App\Support\Moduli;
use App\Support\Piani;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * L'iscrizione autonoma: chi arriva dalla pagina di accesso apre il proprio
 * studio, con il piano gratuito e sé stesso come amministratore.
 *
 * **Non si sceglie la password qui.** Si lascia nome, studio ed email, e
 * l'email riceve il link per sceglierla: lo stesso dell'invito di un collega
 * (`PasswordController::imposta`). Finché il link non è usato l'account ha una
 * password casuale che nessuno conosce, e quindi:
 *
 * - l'indirizzo è verificato senza una colonna e una pagina in più: chi non
 *   legge quella casella non entra;
 * - iscrivere l'indirizzo di un altro non dà niente a chi lo fa.
 *
 * La risposta è sempre la stessa, che l'indirizzo sia nuovo o già registrato:
 * come per il recupero della password, una risposta diversa direbbe a
 * chiunque chi usa CantiereBoard. A un indirizzo già registrato si manda il
 * link di recupero, che è comunque quello che gli serve.
 */
class IscrizioneController extends Controller
{
    /** Per la pagina di accesso: se mostrare il link, e cosa comprende il piano. */
    public function stato(): JsonResponse
    {
        if (! Piani::iscrizioneAperta()) {
            return response()->json(['aperta' => false]);
        }

        $piano = config('piani.piani.'.config('piani.piano_iscrizione'));

        return response()->json([
            'aperta' => true,
            'piano' => is_array($piano) ? [
                'nome' => $piano['nome'] ?? null,
                'utenti' => $piano['utenti'] ?? null,
                'cantieri' => $piano['cantieri'] ?? null,
            ] : null,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        // 404 e non 403: con l'iscrizione chiusa la rotta, per chi sta fuori,
        // non esiste.
        abort_unless(Piani::iscrizioneAperta(), 404);

        $data = $request->validate([
            'nome' => ['required', 'string', 'max:255'],
            'studio' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'privacy' => ['accepted'],
            // Un campo che la pagina tiene nascosto: una persona lo lascia
            // vuoto, un programma che riempie tutto quello che trova no.
            'sito' => ['nullable', 'string', 'max:255'],
        ], [
            'privacy.accepted' => 'Per aprire lo studio serve aver letto l\'informativa sulla privacy.',
        ]);

        $email = Str::lower(trim($data['email']));
        $risposta = response()->json([
            'messaggio' => "Ti abbiamo scritto a {$email}: apri il link nel messaggio per scegliere la password ed entrare.",
        ], 201);

        // Al programma si risponde come a una persona: un errore gli
        // insegnerebbe quale campo lasciare vuoto.
        if (! empty($data['sito'])) {
            return $risposta;
        }

        $esistente = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();

        if ($esistente !== null) {
            // Il broker limita già a un messaggio al minuto per indirizzo:
            // iscriversi due volte di fila non diventa un modo di riempirne la
            // casella.
            Password::sendResetLink(['email' => $esistente->email]);

            return $risposta;
        }

        try {
            DB::transaction(function () use ($data, $email) {
                $studio = app(NuovaOrganizzazione::class)->crea([
                    'nome' => trim($data['studio']),
                    'piano' => config('piani.piano_iscrizione'),
                ]);

                $utente = User::create([
                    'organization_id' => $studio->id,
                    'name' => trim($data['nome']),
                    'email' => $email,
                    // Provvisoria e irrecuperabile: vedi sopra.
                    'password' => Hash::make(Str::random(48)),
                    'role' => Ruolo::Admin,
                ]);

                // Tutti i moduli dello studio, come al primo amministratore
                // creato da console (`admin:crea`): senza, entrerebbe in
                // un'applicazione vuota.
                $utente->sincronizzaModuli(array_values(array_intersect(
                    array_keys(Moduli::assegnabili()),
                    $studio->moduliAttivi(),
                )));

                // Dentro la transazione: se la posta non parte, lo studio non
                // resta lì senza nessuno che possa entrarci, e riprovare con
                // la stessa email funziona.
                $token = Password::broker()->createToken($utente);
                Mail::to($utente->email)->send(new AccessoUtente($utente, $token, AccessoUtente::MODO_ISCRIZIONE));
            });
        } catch (Throwable $e) {
            Log::error("[iscrizione] non riuscita per {$email}: {$e->getMessage()}");

            throw ValidationException::withMessages([
                'email' => ['Non siamo riusciti a mandarti il messaggio di conferma. Riprova fra qualche minuto.'],
            ]);
        }

        return $risposta;
    }
}
