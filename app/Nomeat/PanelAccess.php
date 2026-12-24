<?php

namespace App\Nomeat;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** How a person gets a password for the site: from a one-time link, or the first one through their own AI. */
class PanelAccess
{
    public const MIN_PASSWORD = 10;

    public const MAX_PASSWORD = 200;

    /** For an AI: what is wrong with the password, without repeating it. */
    public function problem(string $password): ?string
    {
        return match (true) {
            mb_strlen($password) < self::MIN_PASSWORD => 'The password is too short: it needs '.self::MIN_PASSWORD.' characters or more. Ask your user for another one, do not extend it yourself.',
            mb_strlen($password) > self::MAX_PASSWORD => 'The password is too long: up to '.self::MAX_PASSWORD.' characters.',
            count(array_unique(mb_str_split($password))) < 4 => 'The password is too simple: it repeats the same few characters. Ask your user for another one.',
            default => null,
        };
    }

    /** Only the first one: whoever got hold of a key, or talked an AI into it, must not be able to replace a password. */
    public function firstPassword(User $user, string $password): void
    {
        if ($problem = $this->problem($password)) {
            throw new NomeatException($problem);
        }

        $changed = User::whereKey($user->id)->whereNull('password')->update(['password' => Hash::make($password), 'is_admin' => true]);

        if (! $changed) {
            throw new NomeatException('Nothing was changed: your user already had a password for the site. If it is forgotten or the access was taken away, only the person who added them or whoever runs the server can make a new link.');
        }

        $user->refresh();
    }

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
