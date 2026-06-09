<?php

use Illuminate\Support\Facades\Route;

/*
| La SPA Vue gestisce il routing lato client: qualunque richiesta che non
| sia un'API o un file statico restituisce la pagina che monta l'applicazione.
*/
Route::get('/{any?}', function () {
    return view('app');
})->where('any', '^(?!api).*$')->name('spa');
