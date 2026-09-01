<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Regole\PasswordSicura;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as RegolePassword;
use Illuminate\Validation\ValidationException;

/**
 * Recupero della password e primo accesso su invito.
 *
 * Sono lo stesso meccanismo — un token a tempo salvato in
 * `password_reset_tokens` che autorizza a scrivere una nuova password — e per
 * questo condividono la rotta di conferma. Cambia solo come il token è arrivato
 * all'utente: chiesto da lui, oppure spedito quando l'account è stato creato.
 */
class PasswordController extends Controller
{
    /**
     * Invia il link di recupero.
     *
     * Risponde **sempre allo stesso modo**, che l'email esista o no: una
     * risposta diversa direbbe a chiunque quali indirizzi sono registrati.
     * Anche il caso di un'organizzazione sospesa passa da qui in silenzio.
     */
    public function richiedi(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
        ]);

        $stato = Password::sendResetLink($data);

        // Il broker limita già a una richiesta ogni 60 secondi per indirizzo:
        // l'unico caso che val la pena distinguere è proprio quello, altrimenti
        // chi ricarica la pagina crede di non aver ricevuto niente.
        if ($stato === Password::RESET_THROTTLED) {
            return response()->json([
                'messaggio' => 'Abbiamo appena inviato un messaggio a questo indirizzo. Controlla la posta e riprova fra un minuto.',
            ]);
        }

        return response()->json([
            'messaggio' => 'Se l\'indirizzo è registrato, riceverai un messaggio con le istruzioni per reimpostare la password.',
        ]);
    }

    /**
     * Scrive la nuova password consumando il token.
     *
     * Vale sia per il recupero sia per il primo accesso su invito: in entrambi
     * i casi la password la sceglie la persona, e nessun altro la conosce.
     */
    public function imposta(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', PasswordSicura::regola()],
        ]);

        $stato = Password::reset($data, function (User $utente, string $password) {
            $utente->password = $password;

            // Il token di "ricordami" va invalidato: se qualcuno era entrato
            // con la vecchia password, cambiarla deve buttarlo fuori.
            $utente->setRememberToken(Str::random(60));
            $utente->save();

            // Anche i token API esistenti: reimpostare la password è ciò che si
            // fa quando si teme che qualcun altro sia dentro.
            $utente->tokens()->delete();

            event(new PasswordReset($utente));
        });

        if ($stato !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'token' => ['Il link non è più valido: potrebbe essere scaduto o già usato. Richiedine un altro dalla pagina di accesso.'],
            ]);
        }

        return response()->json([
            'messaggio' => 'Password impostata. Ora puoi accedere.',
        ]);
    }
}
