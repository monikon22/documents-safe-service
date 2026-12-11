<?php

use App\Http\Controllers\Testing\DocumentTestingController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Testing routes
|--------------------------------------------------------------------------
|
| Loaded from bootstrap/app.php only when documents.testing_endpoints is true
| and the environment is not production. They are deliberately outside the
| "web" middleware group (no session, no cookies, no CSRF token): the end-to-end
| tests call them with plain HTTP requests, and since they are never registered
| in production no CSRF exception has to be configured for them.
|
*/

Route::prefix('_testing')->group(function (): void {
    Route::post('documents/{id}/expire', [DocumentTestingController::class, 'expire'])
        ->whereUlid('id')
        ->name('testing.documents.expire');

    Route::post('cleanup', [DocumentTestingController::class, 'cleanup'])
        ->name('testing.cleanup');
});
