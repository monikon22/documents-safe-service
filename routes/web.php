<?php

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
