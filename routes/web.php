<?php

use App\Http\Controllers\DocumentController;
use App\Http\Controllers\DocumentPageController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Pages
|--------------------------------------------------------------------------
|
| HTML pages only. The JSON API lives in a separate block below.
|
*/

Route::get('/', [DocumentPageController::class, 'upload'])->name('documents.upload');
Route::get('/documents', [DocumentPageController::class, 'index'])->name('documents.index');

/*
|--------------------------------------------------------------------------
| JSON API
|--------------------------------------------------------------------------
|
| Same "web" middleware as the pages: session + CSRF (jQuery sends the
| X-CSRF-TOKEN header from the page meta tag).
|
*/

Route::prefix('api')->name('api.')->group(function (): void {
    Route::get('documents', [DocumentController::class, 'index'])->name('documents.index');
    Route::post('documents', [DocumentController::class, 'store'])
        ->middleware('throttle:uploads')
        ->name('documents.store');
    Route::delete('documents/{id}', [DocumentController::class, 'destroy'])
        ->whereUlid('id')
        ->middleware('throttle:deletions')
        ->name('documents.destroy');
});
