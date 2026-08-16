<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Le preferenze personali: come questo utente vuole vedere l'applicazione.
 *
 * Sono di chi le imposta e basta — non c'è niente da condividere e nessun
 * controllo di organizzazione.
 *
 * **Le chiavi valide sono elencate qui**, non accettate come arrivano: una
 * colonna JSON che prende qualunque cosa diventa in fretta un deposito di
 * roba che nessuno sa più se serva, e un posto dove un client può scrivere
 * quanto vuole.
 */
class PreferenzeController extends Controller
{
    /** chiave => regola di validazione del valore. */
    private const AMMESSE = [
        // Nella dashboard: mostrare o no le lavorazioni già scadute e non
        // ancora finite. Chi lavora su piani lunghi le ha sempre lì e le
        // considera rumore; chi segue commesse brevi le vuole in faccia.
        'mostra_lavorazioni_in_ritardo' => 'boolean',
    ];

    public function index(Request $request): JsonResponse
    {
        return response()->json($request->user()->preferenze ?? []);
    }

    public function update(Request $request): JsonResponse
    {
        $dati = $request->validate(
            collect(self::AMMESSE)->mapWithKeys(fn ($regola, $chiave) => [$chiave => ['sometimes', $regola]])->all()
        );

        $utente = $request->user();

        // Merge e non sostituzione: chi cambia una casella non deve azzerare
        // le altre solo perché il suo client non le conosceva.
        $utente->preferenze = array_merge($utente->preferenze ?? [], $dati);
        $utente->save();

        return response()->json($utente->preferenze);
    }
}
