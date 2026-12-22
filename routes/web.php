<?php

use App\Http\Controllers\Panel\AuthController;
use App\Http\Controllers\Panel\GroupController;
use App\Http\Controllers\Panel\PersonController;
use App\Http\Controllers\Panel\QuestionController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/groups');

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'show'])->name('login');
    Route::post('/login', [AuthController::class, 'login']);
});

Route::middleware('throttle:20,1')->group(function () {
    Route::get('/setup/{token}', [AuthController::class, 'setup']);
    Route::post('/setup/{token}', [AuthController::class, 'savePassword']);
});

Route::middleware(['auth', 'admin'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);

    Route::get('/groups', [GroupController::class, 'index']);
    Route::post('/groups', [GroupController::class, 'store']);
    Route::get('/groups/{id}', [GroupController::class, 'show'])->whereNumber('id');
    Route::put('/groups/{id}', [GroupController::class, 'update'])->whereNumber('id');
    Route::put('/groups/{id}/visibility', [GroupController::class, 'visibility'])->whereNumber('id');
    Route::delete('/groups/{id}', [GroupController::class, 'destroy'])->whereNumber('id');
    Route::delete('/groups/{id}/members/{userId}', [GroupController::class, 'removeMember'])->whereNumber(['id', 'userId']);

    Route::post('/groups/{id}/notes', [GroupController::class, 'addNote'])->whereNumber('id');
    Route::delete('/notes/{noteId}', [GroupController::class, 'removeNote'])->whereNumber('noteId');

    Route::get('/questions', [QuestionController::class, 'index']);
    Route::post('/questions/{id}/answer', [QuestionController::class, 'answer'])->whereNumber('id');
    Route::post('/telegram', [QuestionController::class, 'connectTelegram']);
    Route::delete('/telegram', [QuestionController::class, 'disconnectTelegram']);

    Route::get('/people', [PersonController::class, 'index']);
    Route::post('/people', [PersonController::class, 'store']);
    Route::post('/people/{id}/command', [PersonController::class, 'command'])->whereNumber('id');
    Route::post('/people/{id}/panel', [PersonController::class, 'grantPanel'])->whereNumber('id');
    Route::delete('/people/{id}/panel', [PersonController::class, 'revokePanel'])->whereNumber('id');
    Route::delete('/people/{id}', [PersonController::class, 'disconnect'])->whereNumber('id');
});
