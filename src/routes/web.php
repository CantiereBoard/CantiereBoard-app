<?php

use App\Http\Controllers\FeedIcsController;
use Illuminate\Support\Facades\Route;

/*
| Feed iCalendar di un diagramma pubblicato.
|
| Sta qui e non sotto /api perché è un indirizzo che le persone incollano nel
| proprio calendario: deve restare leggibile e finire in .ics, che è ciò che
| alcuni client si aspettano per riconoscere il formato.
|
| Il token è vincolato a caratteri alfanumerici e trattini: senza il vincolo il
| segnaposto sarebbe goloso e si mangerebbe anche il suffisso .ics.
*/
Route::get('/calendario/{token}.ics', [FeedIcsController::class, 'gantt'])
    ->where('token', '[A-Za-z0-9\-]+')
    ->name('feed.gantt');

/*
| La SPA Vue gestisce il routing lato client: qualunque richiesta che non
| sia un'API o un file statico restituisce la pagina che monta l'applicazione.
*/
Route::get('/{any?}', function () {
    // L'intestazione oltre al meta tag nella pagina: un crawler che non esegue
    // JavaScript la legge comunque, e alcuni la rispettano anche quando
    // ignorano il contenuto della pagina. Sta qui e non solo sulla rotta
    // pubblica perche' questa rotta le serve tutte, /pub compreso.
    return response()
        ->view('app')
        ->header('X-Robots-Tag', 'noindex, nofollow');
})->where('any', '^(?!api).*$')
    // La CSP solo qui, sulla pagina che monta l'app: e' l'unica risposta in
    // cui gira del codice. Vedi PoliticaContenuti.
    ->middleware(\App\Http\Middleware\PoliticaContenuti::class)
    ->name('spa');
