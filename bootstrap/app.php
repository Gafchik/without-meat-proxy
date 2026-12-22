<?php

use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Outside the web group: curl has neither cookies nor a CSRF token
        then: fn () => Route::middleware([SubstituteBindings::class])->group(base_path('routes/files.php')),
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Only the web panel redirects; /mcp answers 401 because it always renders JSON
        $middleware->redirectGuestsTo('/login');
        $middleware->redirectUsersTo('/groups');
        // Changing a password signs the person out everywhere else
        $middleware->authenticateSessions();
        $middleware->web(append: [HandleInertiaRequests::class]);
        $middleware->alias(['admin' => EnsureAdmin::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('mcp') || $request->expectsJson(),
        );
    })->create();
