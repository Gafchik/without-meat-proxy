<?php

use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\Harden;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Outside the web group: curl has neither cookies nor a CSRF token
        then: fn () => Route::middleware([SubstituteBindings::class])->group(base_path('routes/files.php')),
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The ports are open only on the machine itself, so a request can come only through its own nginx.
        // Without this, links would start with http and all visitors would share one login limit
        $middleware->trustProxies(at: '*', headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);
        // Only the web panel redirects; /mcp answers 401 because it always renders JSON
        $middleware->redirectGuestsTo('/login');
        $middleware->redirectUsersTo('/groups');
        // Changing a password signs the person out everywhere else
        $middleware->authenticateSessions();
        $middleware->web(append: [HandleInertiaRequests::class]);
        $middleware->append(Harden::class);
        $middleware->alias(['admin' => EnsureAdmin::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The error of a query carries its values: texts of messages, names, hashes. None of it belongs in a log
        $exceptions->report(function (QueryException $e): bool {
            Log::error('Database error '.$e->getCode().' in: '.$e->getSql(), ['at' => $e->getFile().':'.$e->getLine(), 'driver' => (string) ($e->errorInfo[1] ?? '')]);

            return false;
        });
        $exceptions->dontFlash(['password', 'password_confirmation', 'current_password', 'code', 'answer', 'text']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('mcp') || $request->expectsJson(),
        );
        // Open pages refresh themselves; when a group is gone, the page should leave too, not fill up with error windows
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if (! $request->header('X-Inertia') || ! $request->hasSession()) {
                return null;
            }

            Inertia::flash('notice', 'Такой страницы больше нет, или у тебя нет к ней доступа.');

            return redirect('/groups', 303);
        });
    })->create();
