<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\DueFattori;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * La verifica in due passaggi, vista da chi la usa: accenderla, spegnerla,
 * rifarsi i codici di riserva. E, per chi amministra, toglierla a qualcuno che
 * ha perso il telefono e anche i codici.
 *
 * Facoltativa e non imposta: per uno studio di tre persone con password già
 * robuste è una protezione in più, non una condizione per lavorare, e
 * imporla a chi non ha uno smartphone vorrebbe dire lasciarlo fuori.
 *
 * Ogni cambio chiede la password, e spegnerla chiede anche un codice. Una
 * sessione lasciata aperta su un computer altrui non deve bastare né ad
 * accenderla — il telefono sarebbe quello di un altro, e il titolare
 * resterebbe fuori — né a spegnerla, che è la prima cosa che farebbe chi
 * conosce la password e vuole entrare da solo.
 */
class DueFattoriController extends Controller
{
    public function stato(Request $request): JsonResponse
    {
        $utente = $request->user();

        return response()->json([
            'attiva' => DueFattori::attiva($utente),
            'dal' => $utente->due_fattori_attivo_dal?->toIso8601String(),
            'codici_riserva_rimasti' => DueFattori::attiva($utente) ? DueFattori::codiciRiservaRimasti($utente) : null,
        ]);
    }

    /**
     * Un seme nuovo da mettere nell'app. Ancora spento: ogni volta che si
     * ricomincia ne nasce un altro, e il precedente non vale più.
     */
    public function prepara(Request $request): JsonResponse
    {
        $utente = $request->user();
        abort_if(DueFattori::attiva($utente), 409, 'La verifica in due passaggi è già accesa: per rifarla, prima spegnila.');

        $segreto = DueFattori::prepara($utente);

        return response()->json([
            // Il seme anche in chiaro, a gruppi di quattro: chi apre la
            // pagina dal telefono stesso non può inquadrare il proprio
            // schermo, e lo scrive a mano nell'app.
            'segreto' => trim(chunk_split($segreto, 4, ' ')),
            'indirizzo' => DueFattori::indirizzo($utente),
        ]);
    }

    public function attiva(Request $request): JsonResponse
    {
        $dati = $request->validate([
            'password' => ['required', 'string'],
            'codice' => ['required', 'string', 'max:32'],
        ]);

        $utente = $request->user();
        $this->controllaPassword($utente, $dati['password']);

        $codici = DueFattori::conferma($utente, $dati['codice']);
        if ($codici === null) {
            throw ValidationException::withMessages([
                'codice' => 'Il codice non corrisponde. Controlla che l\'ora del telefono sia giusta e scrivi quello che vedi adesso.',
            ]);
        }

        // Come per il cambio della password: le altre sessioni si chiudono.
        // Chi accende la verifica perché teme che la password sia in giro
        // vuole che chi l'ha usata resti fuori da subito, non alla scadenza.
        $utente->tokens()->whereKeyNot($utente->currentAccessToken()->getKey())->delete();

        return response()->json(['attiva' => true, 'codici_riserva' => $codici]);
    }

    public function codiciRiserva(Request $request): JsonResponse
    {
        $dati = $request->validate(['password' => ['required', 'string']]);

        $utente = $request->user();
        abort_unless(DueFattori::attiva($utente), 409, 'La verifica in due passaggi è spenta.');
        $this->controllaPassword($utente, $dati['password']);

        return response()->json(['codici_riserva' => DueFattori::nuoviCodiciRiserva($utente)]);
    }

    public function disattiva(Request $request): JsonResponse
    {
        $dati = $request->validate([
            'password' => ['required', 'string'],
            'codice' => ['required', 'string', 'max:32'],
        ]);

        $utente = $request->user();
        $this->controllaPassword($utente, $dati['password']);

        if (! DueFattori::verifica($utente, $dati['codice'])) {
            throw ValidationException::withMessages([
                'codice' => 'Il codice non è giusto, o è già stato usato. Va bene anche un codice di riserva.',
            ]);
        }

        DueFattori::spegni($utente);

        return response()->json(['attiva' => false]);
    }

    /**
     * Chi amministra la toglie a un utente che non riesce più a entrare:
     * telefono perso e codici di riserva introvabili. Non la accende al posto
     * suo, perché il telefono è dell'utente.
     */
    public function azzera(Request $request, User $user): JsonResponse
    {
        abort_unless(
            $request->user()->puoGestire($user),
            403,
            'Non puoi modificare un utente di pari livello o superiore al tuo.'
        );

        DueFattori::spegni($user);

        return response()->json(['due_fattori' => false]);
    }

    private function controllaPassword(User $utente, string $password): void
    {
        if (! Hash::check($password, $utente->password)) {
            throw ValidationException::withMessages([
                'password' => 'La password non è quella giusta.',
            ]);
        }
    }
}
