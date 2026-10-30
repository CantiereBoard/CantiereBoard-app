<?php

namespace App\Http\Controllers;

use App\Regole\PasswordSicura;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Cambiare la **propria** password, sapendo quella di adesso.
 *
 * Prima non si poteva: o la reimpostava un amministratore, o si passava dal
 * giro dell'email di recupero. Va bene finché è un ripiego, non quando si
 * chiede a tutti di rifarla — mandare tutti a cercare un'email per una cosa che
 * si fa da dentro sarebbe stato un modo per farla rimandare.
 *
 * Serve la password attuale. Un token rubato o una sessione lasciata aperta su
 * un computer altrui permetterebbero altrimenti di **cambiare la serratura**:
 * chiedere quella di adesso è ciò che distingue chi è l'utente da chi si trova
 * la sua sessione davanti.
 */
class PasswordPropriaController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $dati = $request->validate([
            'attuale' => ['required', 'string'],
            'password' => ['required', 'confirmed', PasswordSicura::regola()],
        ], [
            'password.confirmed' => 'Le due password non coincidono.',
        ]);

        $utente = $request->user();

        if (! Hash::check($dati['attuale'], $utente->password)) {
            // Un errore di validazione e non un 403: è il campo a essere
            // sbagliato, e va segnalato accanto al campo.
            throw ValidationException::withMessages([
                'attuale' => 'La password attuale non è quella giusta.',
            ]);
        }

        // La stessa di prima non è un cambio, ed è esattamente quello che
        // farebbe chi vuole togliersi di mezzo la schermata.
        if (Hash::check($dati['password'], $utente->password)) {
            throw ValidationException::withMessages([
                'password' => 'La password nuova dev\'essere diversa da quella attuale.',
            ]);
        }

        $utente->password = Hash::make($dati['password']);
        $utente->deve_cambiare_password = false;
        $utente->save();

        // Le altre sessioni si chiudono: chi cambia la password perché teme
        // che qualcuno la conosca vuole proprio questo, e una sessione rubata
        // sopravviveva al cambio. Resta aperta solo quella da cui la si cambia.
        $utente->tokens()->whereKeyNot($utente->currentAccessToken()->getKey())->delete();

        return response()->json([
            'cambiata' => true,
            'messaggio' => 'Password aggiornata.',
        ]);
    }
}
