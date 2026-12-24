<?php

namespace App\Http\Middleware;

use App\Nomeat\Chats;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/** Gives every new MCP connection a number, which programs send back with each call. See Chats. */
class NumberChats
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->json('method') === 'initialize') {
            $response->headers->set(Chats::HEADER, (string) Str::uuid());
        }

        return $response;
    }
}
