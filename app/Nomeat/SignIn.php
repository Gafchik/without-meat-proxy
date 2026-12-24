<?php

namespace App\Nomeat;

use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

/** Coming into the web panel: how often one may try, and what is asked. */
class SignIn
{
    public function __construct(private SecondFactor $second, private PanelAccess $access, private Journal $journal) {}

    /** @return User|'often'|'wrong'|'code'|'wrong_code' */
    public function attempt(string $handle, string $password, ?string $code): User|string
    {
        if ($this->tooOften($handle)) {
            return 'often';
        }

        if (! Auth::validate(['handle' => $handle, 'password' => $password, 'is_admin' => true])) {
            return 'wrong';
        }

        $user = User::firstWhere('handle', $handle);

        if ($this->second->enabled($user)) {
            if ($code === null || trim($code) === '') {
                return 'code';
            }

            // Counted for the account and before the check: guessing six digits from many places must not pay off
            if (RateLimiter::hit("nomeat:code:{$user->id}", 3600) > 10) {
                return 'often';
            }

            if (! $this->second->passes($user, $code)) {
                return 'wrong_code';
            }

            RateLimiter::clear("nomeat:code:{$user->id}");
        }

        RateLimiter::clear($this->key($handle));
        $this->enter($user);

        return $user;
    }

    /** A forgotten password is replaced with a spare code. Says only whether it worked. */
    public function recover(string $handle, string $code, string $password): ?User
    {
        $user = User::where('is_admin', true)->firstWhere('handle', $handle);

        // For unknown names too, so that the pause does not tell who is here
        if (RateLimiter::hit('nomeat:recover:'.Network::current(), 3600) > 10 || RateLimiter::hit('nomeat:recover-account:'.hash('sha256', $handle), 86400) > 20) {
            return null;
        }

        if (! $user || ! $this->second->spend($user, $code)) {
            return null;
        }

        $this->access->change($user, $password);
        $this->enter($user);

        return $user;
    }

    public function enter(User $user): void
    {
        $known = $this->places($user);
        Auth::login($user, remember: true);
        request()->session()->regenerate();
        $this->journal->add($user, $known === [] || in_array(Network::current(), $known, true) ? 'login' : 'login_new_place');
    }

    private function tooOften(string $handle): bool
    {
        $here = Network::current();

        if (RateLimiter::hit($this->key($handle), 60) > 5 || RateLimiter::hit("panel-login-from:{$here}", 600) > 50) {
            return true;
        }

        $account = 'panel-login-to:'.hash('sha256', $handle);
        $user = User::firstWhere('handle', $handle);

        // Many computers guessing one password. The person is not locked out by it where they have been before
        return ! ($user && in_array($here, $this->places($user), true))
            && RateLimiter::hit($account, 86400) > config('nomeat.logins_per_account');
    }

    /** @return list<string> networks this person has come in from lately */
    private function places(User $user): array
    {
        return SecurityEvent::where('user_id', $user->id)->whereIn('kind', ['login', 'login_new_place'])->pluck('detail')
            ->map(fn (?array $detail) => Network::of($detail['ip'] ?? null))->unique()->values()->all();
    }

    private function key(string $handle): string
    {
        return 'panel-login:'.hash('sha256', $handle).'|'.Network::current();
    }
}
