<?php

use App\Http\Controllers\FileController;
use App\Http\Controllers\Panel\ConnectController;
use App\Nomeat\WakeLoop;
use Illuminate\Support\Facades\Route;

// Asked every few seconds by the loop that wakes a chat; the code in the link is the only key
Route::get('/wake/{id}/{code}', fn (WakeLoop $watch, string $id, string $code) => response()->noContent($watch->poll((int) $id, $code, request()->boolean('start'))))->where(['id' => '[0-9]{1,18}', 'code' => '[0-9a-f]{40}']);

// The command that Claude runs from an invitation puts the key straight into the settings, so it never shows up in a chat
Route::post('/connect/{code}/key', [ConnectController::class, 'key'])->middleware('throttle:visitors')->where('code', '[A-Za-z0-9]{48}');

// The signature in the link is the only key: curl on the other side has no token
Route::middleware('signed:relative')->group(function () {
    Route::put('/files/{attachment}/upload', [FileController::class, 'upload'])->name('files.upload');
    Route::get('/files/{attachment}', [FileController::class, 'download'])->name('files.download');
});
