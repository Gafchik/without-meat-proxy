<?php

namespace App\Nomeat;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** One-time links with which a person sets their own password, so nobody has to send one around. */
class PanelAccess
{
    public function grant(User $user): string
    {
        $user->update(['is_admin' => true]);
        $token = Str::random(48);
        Cache::put($this->key($token), $user->id, now()->addHours(config('nomeat.setup_hours')));

        return url("/setup/{$token}");
    }

    public function owner(string $token): ?User
    {
        // The access may have been taken back before the link was used
        return User::where('is_admin', true)->find(Cache::get($this->key($token)));
    }

    public function setPassword(string $token, string $password): ?User
    {
        $user = $this->owner($token);

        if ($user === null || Cache::pull($this->key($token)) === null) {
            return null;
        }

        $user->update(['password' => $password]);

        return $user;
    }

    private function key(string $token): string
    {
        return 'nomeat:setup:'.hash('sha256', $token);
    }
}
