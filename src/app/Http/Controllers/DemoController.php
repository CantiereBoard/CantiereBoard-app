<?php

namespace App\Http\Controllers;

use App\Support\Demo;
use Illuminate\Http\JsonResponse;

/**
 * Le credenziali della demo, per la pagina di accesso.
 *
 * Senza login, perché servono proprio a chi non è ancora entrato. Fuori dalla
 * demo risponde null e la pagina di accesso resta quella di sempre: la
 * password di un account vero non passa mai di qui.
 */
class DemoController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json(Demo::perFrontend());
    }
}
