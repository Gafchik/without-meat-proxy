<?php

namespace App\Http\Middleware;

use App\Nomeat\Questions;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'me' => fn () => $request->user()?->only('id', 'handle', 'name'),
            'waiting' => fn () => $request->user() ? app(Questions::class)->open($request->user())->count() : 0,
        ];
    }
}
