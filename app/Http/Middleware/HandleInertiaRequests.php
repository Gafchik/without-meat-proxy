<?php

namespace App\Http\Middleware;

use App\Nomeat\Outbox;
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
            'me' => fn () => $request->user()?->only('handle', 'name'),
            // A forgotten password comes back only with a spare code, so the panel reminds to keep some
            'no_codes' => fn () => $request->user() ? ($request->user()->recovery_codes ?? []) === [] : false,
            'waiting' => fn () => $request->user() ? app(Questions::class)->open($request->user())->count() + app(Outbox::class)->open($request->user())->count() : 0,
            'open_groups' => config('nomeat.open_groups'),
            'stopped' => fn () => $request->user()?->stopped_at !== null,
        ];
    }
}
