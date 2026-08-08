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
    return view('app');
})->where('any', '^(?!api).*$')->name('spa');
