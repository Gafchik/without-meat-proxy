<?php

use App\Http\Controllers\FileController;
use Illuminate\Support\Facades\Route;

// The signature in the link is the only key: curl on the other side has no token
Route::middleware('signed:relative')->group(function () {
    Route::put('/files/{attachment}/upload', [FileController::class, 'upload'])->name('files.upload');
    Route::get('/files/{attachment}', [FileController::class, 'download'])->name('files.download');
});
