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

    public function __construct(private People $people, private Journal $journal) {}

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
            throw new NomeatException('Nothing was changed: your user already had a password for the site. A forgotten one is replaced on the page '.rtrim((string) config('app.url'), '/').'/recover with a spare code, or by whoever runs the server.');
        }

        $this->changed($user->refresh());
    }

    public function grant(User $user): string
    {
        $user->update(['is_admin' => true]);
        $token = Str::random(48);
        Cache::put($this->key($token), ['id' => $user->id, 'stamp' => $this->stamp($user)], now()->addHours(config('nomeat.setup_hours')));

        return url("/setup/{$token}");
    }

    public function owner(string $token): ?User
    {
        $link = Cache::get($this->key($token));
        // The access may have been taken back before the link was used
        $user = is_array($link) ? User::where('is_admin', true)->find($link['id']) : null;

        return $user && hash_equals($this->stamp($user), $link['stamp']) ? $user : null;
    }

    public function setPassword(string $token, string $password): ?User
    {
        $user = $this->owner($token);

        if ($user === null || Cache::pull($this->key($token)) === null) {
            return null;
        }

        $this->change($user, $password);

        return $user;
    }

    /** Signs the person out everywhere else. Links made earlier stop working: they carry a trace of the old password. */
    public function change(User $user, string $password): void
    {
        $user->update(['password' => $password]);
        $this->changed($user);
    }

    private function changed(User $user): void
    {
        $user->setRememberToken(Str::random(60));
        $user->save();
        $this->people->claimed($user);
        $this->people->forgetLinks($user);
        $this->journal->add($user, 'password_changed');
    }

    private function stamp(User $user): string
    {
        return hash_hmac('sha256', "{$user->id}:{$user->password}", config('app.key'));
    }

    private function key(string $token): string
    {
        return 'nomeat:setup:'.hash('sha256', $token);
    }
}
