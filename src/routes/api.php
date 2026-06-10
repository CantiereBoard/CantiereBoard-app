<?php

use App\Http\Controllers\ArtigianoController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\CantiereController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\DocumentTypeController;
use App\Http\Controllers\ImpresaController;
use Illuminate\Support\Facades\Route;

// --- Autenticazione ---
Route::post('/login', [AuthController::class, 'login']);

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);

    // Dashboard di riepilogo
    Route::get('/dashboard', [DashboardController::class, 'index']);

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
    Route::post('cantieri/{cantiere}/imprese', [CantiereController::class, 'attachImpresa']);
    Route::delete('cantieri/{cantiere}/imprese/{impresa}', [CantiereController::class, 'detachImpresa']);
    Route::post('cantieri/{cantiere}/artigiani', [CantiereController::class, 'attachArtigiano']);
    Route::delete('cantieri/{cantiere}/artigiani/{artigiano}', [CantiereController::class, 'detachArtigiano']);

    // Documenti
    Route::post('documents', [DocumentController::class, 'store']);
    Route::get('documents/{document}/download', [DocumentController::class, 'download']);
    Route::delete('documents/{document}', [DocumentController::class, 'destroy']);
});
