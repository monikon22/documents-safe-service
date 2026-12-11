<?php

use App\Http\Controllers\DocumentController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::prefix('api')->name('api.')->group(function (): void {
    Route::post('documents', [DocumentController::class, 'store'])
        ->middleware('throttle:uploads')
        ->name('documents.store');
});
