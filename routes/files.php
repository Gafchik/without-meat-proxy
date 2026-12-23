<?php

use App\Http\Controllers\FileController;
use App\Nomeat\CodexWatch;
use Illuminate\Support\Facades\Route;

// Asked every few seconds by the loop that wakes Codex; the code in the link is the only key
Route::get('/wake/{id}/{code}', fn (CodexWatch $watch, string $id, string $code) => response()->noContent(match ($watch->hasNew((int) $id, $code)) {
    true => 200,
    false => 204,
    null => 410,
}))->where(['id' => '[0-9]{1,18}', 'code' => '[0-9a-f]{40}']);

// The signature in the link is the only key: curl on the other side has no token
Route::middleware('signed:relative')->group(function () {
    Route::put('/files/{attachment}/upload', [FileController::class, 'upload'])->name('files.upload');
    Route::get('/files/{attachment}', [FileController::class, 'download'])->name('files.download');
});
