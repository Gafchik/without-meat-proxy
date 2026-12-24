<?php

namespace App\Providers;

use App\Models\Key;
use App\Nomeat\Keys;
use App\Nomeat\Network;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Events\TokenAuthenticated;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Sanctum::usePersonalAccessTokenModel(Key::class);
        Sanctum::authenticateAccessTokensUsing(fn (Key $key, bool $valid) => $valid && app(Keys::class)->fresh($key));
        Event::listen(fn (TokenAuthenticated $event) => app(Keys::class)->used($event->token));

        // Whoever is not signed in, by network: one visitor has a whole range of IPv6 addresses
        RateLimiter::for('visitors', fn () => Limit::perMinute(20)->by(Network::current()));
    }
}
