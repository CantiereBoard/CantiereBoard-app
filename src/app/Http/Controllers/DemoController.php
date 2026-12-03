<?php

namespace App\Http\Controllers;

use App\Support\Demo;
use Illuminate\Http\JsonResponse;

/**
 * Le credenziali della demo, per la pagina di accesso.
 *
 * Senza login, perché servono proprio a chi non è ancora entrato. Fuori dalla
 * demo `demo` è null e la pagina di accesso resta quella di sempre: la
 * password di un account vero non passa mai di qui.
 *
 * Dentro una chiave e non come risposta intera: `response()->json(null)`
 * esce come `{}`, che per il browser è un oggetto, quindi «vero», e la pagina
 * di accesso di ogni installazione avrebbe mostrato un riquadro della demo
 * vuoto.
 */
class DemoController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json(['demo' => Demo::perFrontend()]);
    }
}
