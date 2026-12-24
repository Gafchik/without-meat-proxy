<?php

use App\Http\Controllers\Panel\AuthController;
use App\Http\Controllers\Panel\ConnectController;
use App\Http\Controllers\Panel\FridgeController;
use App\Http\Controllers\Panel\GroupController;
use App\Http\Controllers\Panel\PersonController;
use App\Http\Controllers\Panel\QuestionController;
use App\Http\Controllers\Panel\SecurityController;
use App\Http\Controllers\Panel\SessionController;
use Illuminate\Support\Facades\Route;

// Longer numbers do not fit the database, so they are simply not found
Route::patterns(array_fill_keys(['id', 'userId', 'noteId'], '[0-9]{1,18}'));

Route::redirect('/', '/groups');

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'show'])->name('login');
    Route::post('/login', [AuthController::class, 'login']);
    Route::get('/register', [AuthController::class, 'registration']);
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:visitors');
    Route::get('/recover', [AuthController::class, 'recovery']);
    Route::post('/recover', [AuthController::class, 'recover'])->middleware('throttle:visitors');
});

Route::middleware('throttle:visitors')->group(function () {
    Route::get('/setup/{token}', [AuthController::class, 'setup']);
    Route::post('/setup/{token}', [AuthController::class, 'savePassword']);
    Route::get('/connect/{code}', [ConnectController::class, 'show']);
    Route::post('/connect/{code}', [ConnectController::class, 'reveal']);
});

Route::middleware(['auth', 'admin'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);

    Route::get('/groups', [GroupController::class, 'index']);
    Route::post('/groups', [GroupController::class, 'store']);
    Route::post('/groups/join', [GroupController::class, 'join']);
    Route::post('/groups/{id}/connect', [GroupController::class, 'connect']);
    Route::post('/groups/{id}/leave', [GroupController::class, 'leave']);
    Route::get('/groups/{id}', [GroupController::class, 'show']);
    Route::put('/groups/{id}', [GroupController::class, 'update']);
    Route::put('/groups/{id}/visibility', [GroupController::class, 'visibility']);
    Route::delete('/groups/{id}', [GroupController::class, 'destroy']);
    Route::post('/groups/{id}/invites', [GroupController::class, 'invite']);
    Route::put('/groups/{id}/members/{userId}/inviting', [GroupController::class, 'allowInviting']);
    Route::put('/groups/{id}/retention', [GroupController::class, 'retention']);
    Route::delete('/groups/{id}/bans/{userId}', [GroupController::class, 'unban']);
    Route::put('/notes/{noteId}/approve', [GroupController::class, 'approveNote']);
    Route::delete('/groups/{id}/members/{userId}', [GroupController::class, 'removeMember']);

    Route::put('/groups/{id}/signature', [GroupController::class, 'sign']);
    Route::post('/groups/{id}/notes', [GroupController::class, 'addNote']);
    Route::delete('/notes/{noteId}', [GroupController::class, 'removeNote']);

    Route::get('/questions', [QuestionController::class, 'index']);
    Route::post('/questions/{id}/answer', [QuestionController::class, 'answer']);
    Route::delete('/questions/{id}', [QuestionController::class, 'close']);
    Route::post('/knocks/{id}/let-in', [QuestionController::class, 'letIn']);
    Route::post('/knocks/{id}/block', [QuestionController::class, 'turnAway']);
    Route::post('/outgoing/{id}/approve', [QuestionController::class, 'approve']);
    Route::post('/outgoing/{id}/refuse', [QuestionController::class, 'refuse']);
    Route::get('/outgoing/{id}/files/{fileId}', [QuestionController::class, 'file'])->where('fileId', '[0-9a-z]{26}');
    Route::delete('/messages/{id}', [QuestionController::class, 'recall']);
    Route::post('/telegram', [QuestionController::class, 'connectTelegram']);
    Route::delete('/telegram', [QuestionController::class, 'disconnectTelegram']);

    Route::get('/fridge', [FridgeController::class, 'index']);
    Route::delete('/fridge/{id}', [FridgeController::class, 'destroy']);

    Route::get('/sessions', [SessionController::class, 'index']);
    Route::delete('/sessions/{id}', [SessionController::class, 'destroy']);

    Route::get('/security', [SecurityController::class, 'index']);
    Route::post('/security/stop', [SecurityController::class, 'stop']);
    Route::delete('/security/stop', [SecurityController::class, 'resume']);
    Route::put('/security/presence', [SecurityController::class, 'presence']);
    Route::delete('/security/account', [SecurityController::class, 'deleteAccount']);
    Route::post('/security/keys/{id}/open', [SecurityController::class, 'openKey']);
    Route::post('/security/places/{id}/allow', [SecurityController::class, 'allowPlace']);
    Route::delete('/security/keys', [SecurityController::class, 'revokeKeys']);
    Route::delete('/security/keys/{id}', [SecurityController::class, 'revokeKey']);
    Route::put('/security/password', [SecurityController::class, 'changePassword']);
    Route::post('/security/sign-out', [SecurityController::class, 'signOutElsewhere']);
    Route::post('/security/codes', [SecurityController::class, 'newCodes']);
    Route::post('/security/second-factor', [SecurityController::class, 'startSecondFactor']);
    Route::put('/security/second-factor', [SecurityController::class, 'enableSecondFactor']);
    Route::delete('/security/second-factor', [SecurityController::class, 'disableSecondFactor']);

    Route::get('/people', [PersonController::class, 'index']);
    Route::post('/people', [PersonController::class, 'store']);
    Route::put('/people/{id}/trust', [PersonController::class, 'trust']);
    Route::put('/people/{id}/block', [PersonController::class, 'block']);
    Route::put('/me/name', [PersonController::class, 'rename']);
    Route::post('/people/{id}/command', [PersonController::class, 'command']);
    Route::post('/people/{id}/panel', [PersonController::class, 'grantPanel']);
    Route::delete('/people/{id}/panel', [PersonController::class, 'revokePanel']);
    Route::delete('/people/{id}', [PersonController::class, 'disconnect']);
});
