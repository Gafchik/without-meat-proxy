<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Checked on every request, so taking the access away works at once. */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()->is_admin) {
            Auth::logout();
            $request->session()->invalidate();

            return redirect('/login');
        }

        return $next($request);
    }
}
