<?php

use App\Http\Controllers\ArtigianoController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\CantiereController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\DocumentTypeController;
use App\Http\Controllers\ImpresaController;
use App\Http\Controllers\PubCantiereController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VerbaleController;
use Illuminate\Support\Facades\Route;

// --- Pagine pubbliche (nessuna autenticazione richiesta) ---
Route::get('/pub/cantieri/{token}', [PubCantiereController::class, 'show']);
Route::get('/pub/cantieri/{token}/documenti/{document}', [PubCantiereController::class, 'downloadDocumento']);

// --- Autenticazione ---
Route::post('/login', [AuthController::class, 'login']);

// Il middleware 'scrittura' vale per tutto il gruppo autenticato: nega in
// blocco POST/PUT/DELETE agli utenti di sola lettura, così un permesso
// dimenticato su una singola rotta non diventa una falla.
Route::middleware(['auth:sanctum', 'scrittura'])->group(function () {

    // --- Modulo base: sempre disponibile a chiunque sia autenticato --------

    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);

    // Utenti: elenco accessibile a tutti (serve per la condivisione),
    // creazione/modifica/eliminazione riservate agli amministratori.
    Route::get('users', [UserController::class, 'index']);
    Route::middleware('admin')->group(function () {
        // Prima di 'users/{user}' non serve alcun accorgimento d'ordine:
        // non esiste una GET su singolo utente con cui possa collidere.
        Route::get('users/opzioni', [UserController::class, 'opzioni']);
        Route::post('users', [UserController::class, 'store']);
        Route::put('users/{user}', [UserController::class, 'update']);
        Route::delete('users/{user}', [UserController::class, 'destroy']);
    });

    // --- Modulo sicurezza cantieri ----------------------------------------
    // Tutto ciò che segue è raggiungibile solo da chi ha il modulo attivo,
    // sia a livello di organizzazione sia a livello di utente.

    Route::middleware('module:sicurezza')->group(function () {

        // Dashboard di riepilogo
        Route::get('/dashboard', [DashboardController::class, 'index']);

        // Condivisione entità con altri utenti
        Route::post('cantieri/{cantiere}/utenti', [CantiereController::class, 'attachUtente']);
        Route::put('cantieri/{cantiere}/utenti/{user}', [CantiereController::class, 'updateUtente']);
        Route::delete('cantieri/{cantiere}/utenti/{user}', [CantiereController::class, 'detachUtente']);
        Route::post('imprese/{impresa}/utenti', [ImpresaController::class, 'attachUtente']);
        Route::put('imprese/{impresa}/utenti/{user}', [ImpresaController::class, 'updateUtente']);
        Route::delete('imprese/{impresa}/utenti/{user}', [ImpresaController::class, 'detachUtente']);
        Route::post('artigiani/{artigiano}/utenti', [ArtigianoController::class, 'attachUtente']);
        Route::put('artigiani/{artigiano}/utenti/{user}', [ArtigianoController::class, 'updateUtente']);
        Route::delete('artigiani/{artigiano}/utenti/{user}', [ArtigianoController::class, 'detachUtente']);

        // Anagrafiche condivise
        // I nomi dei parametri sono forzati al singolare per combaciare con il
        // route-model binding dei controller (Impresa $impresa, ecc.): l'inflector
        // inglese non gestisce i plurali italiani (imprese -> imprese).
        Route::apiResource('imprese', ImpresaController::class)->parameters(['imprese' => 'impresa']);
        Route::apiResource('artigiani', ArtigianoController::class)->parameters(['artigiani' => 'artigiano']);
        Route::apiResource('document-types', DocumentTypeController::class);

        // Cantieri
        Route::apiResource('cantieri', CantiereController::class)->parameters(['cantieri' => 'cantiere']);
        Route::get('cantieri/{cantiere}/checklist', [CantiereController::class, 'checklist']);
        Route::post('cantieri/{cantiere}/token-pubblico', [CantiereController::class, 'generaToken']);
        Route::delete('cantieri/{cantiere}/token-pubblico', [CantiereController::class, 'revocaToken']);
        Route::post('cantieri/{cantiere}/imprese', [CantiereController::class, 'attachImpresa']);
        Route::put('cantieri/{cantiere}/imprese/{impresa}', [CantiereController::class, 'updateImpresa']);
        Route::delete('cantieri/{cantiere}/imprese/{impresa}', [CantiereController::class, 'detachImpresa']);
        Route::post('cantieri/{cantiere}/artigiani', [CantiereController::class, 'attachArtigiano']);
        Route::put('cantieri/{cantiere}/artigiani/{artigiano}', [CantiereController::class, 'updateArtigiano']);
        Route::delete('cantieri/{cantiere}/artigiani/{artigiano}', [CantiereController::class, 'detachArtigiano']);

        // Verbali di cantiere
        Route::get('cantieri/{cantiere}/verbali', [VerbaleController::class, 'index']);
        Route::post('cantieri/{cantiere}/verbali', [VerbaleController::class, 'store']);
        Route::put('verbali/{verbale}', [VerbaleController::class, 'update']);
        Route::delete('verbali/{verbale}', [VerbaleController::class, 'destroy']);
        Route::post('verbali/{verbale}/invia', [VerbaleController::class, 'invia']);

        // Documenti
        Route::post('documents', [DocumentController::class, 'store']);
        Route::put('documents/{document}', [DocumentController::class, 'update']);
        Route::get('documents/{document}/download', [DocumentController::class, 'download']);
        Route::delete('documents/{document}', [DocumentController::class, 'destroy']);

    }); // fine modulo sicurezza

    // --- Modulo progetti e Gantt ------------------------------------------
    // Le rotte arrivano con il port di BuntGant; il gruppo è già predisposto:
    //
    // Route::middleware('module:gantt')->group(function () {
    //     Route::apiResource('progetti', ProgettoController::class);
    //     ...
    // });

});
