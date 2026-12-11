<?php

use App\Http\Controllers\DocumentController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::prefix('api')->name('api.')->group(function (): void {
    Route::get('documents', [DocumentController::class, 'index'])->name('documents.index');
    Route::post('documents', [DocumentController::class, 'store'])
        ->middleware('throttle:uploads')
        ->name('documents.store');
    Route::delete('documents/{id}', [DocumentController::class, 'destroy'])
        ->whereUlid('id')
        ->name('documents.destroy');
});
