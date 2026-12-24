<?php

namespace App\Nomeat;

use App\Models\Key;
use App\Models\KeyPlace;
use App\Models\LinkSession;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Where a key is used from. A copied key shows up in another network or in another program, and there it does
 * nothing until its person says «Это я». Where it was used before, it goes on working. With hands_free nothing
 * is stopped: the person is told and can revoke the key.
 */
class Places
{
    /** Learned from the loop of a chat: it tells the network and nothing about the program. */
    private const LOOP = '*';

    private const MAX_WAITING = 10;

    public function __construct(private Authors $authors, private Journal $journal, private Telegram $telegram, private Keys $keys) {}

    /** Throws when the key came from a place that its person has not confirmed. */
    public function check(Key $key, User $user): void
    {
        $area = Network::area(request()->ip());
        $program = $this->authors->program(request()->userAgent()) ?? '';
        $known = KeyPlace::where('key_id', $key->id)->whereNotNull('allowed_at')->get();
        $programs = $known->where('program', '!=', self::LOOP)->pluck('program')->unique();

        // While a program is being set up, it asks with curl first
        $sameProgram = $programs->contains($program) || $programs->every(fn (string $known) => $known === '');

        if ($known->isEmpty() || ($sameProgram && $known->contains('area', $area))) {
            $programs->contains($program) || $this->remember($key, $area, $program, allowed: true);

            return;
        }

        // Nobody could press the button: no password for the site and no Telegram
        if (! $this->keys->canDecide($user)) {
            $this->remember($key, $area, $program, allowed: true);
            $this->journal->add($user, 'key_moved', ['key' => $key->name]);

            return;
        }

        if (config('nomeat.hands_free')) {
            $this->remember($key, $area, $program, allowed: true);
            $this->journal->add($user, 'key_moved', ['key' => $key->name]);
            $this->tell($user, KeyPlace::where(['key_id' => $key->id, 'area' => $area, 'program' => $program])->sole());

            return;
        }

        $this->ask($key, $user, $area, $program);

        throw new NomeatException('Nothing was done: the key of this computer is used from a network or a program it has never been used from. If it really is your user, they press «Это я» at '.rtrim((string) config('app.url'), '/').'/security or in Telegram; after that repeat the call. Tell them, and do not look for another way.');
    }

    /**
     * The loop of a chat was started where the key was allowed. When it goes on asking from another network,
     * the computer itself has moved, so nobody has to be asked.
     */
    public function moved(LinkSession $session): void
    {
        $area = Network::area(request()->ip());
        $seen = "nomeat:loop-area:{$session->id}";

        if ($session->token_id === null || Cache::get($seen) === $area) {
            return;
        }

        $known = KeyPlace::where('key_id', $session->token_id)->whereNotNull('allowed_at');

        if ((clone $known)->exists() && (clone $known)->where('area', $area)->doesntExist()) {
            $this->remember(Key::findOrFail($session->token_id), $area, self::LOOP, allowed: true);
        }

        Cache::put($seen, $area, now()->addHour());
    }

    /** @return Builder<KeyPlace> places that wait for «Это я» */
    public function waiting(User $user): Builder
    {
        return KeyPlace::with('key')->whereNull('allowed_at')->whereIn('key_id', Key::where('tokenable_id', $user->id)->select('id'))->latest('id');
    }

    /** The person says that a place is not theirs: allowed or not, the key goes. */
    public function disown(User $user, int $id): bool
    {
        $place = KeyPlace::whereIn('key_id', Key::where('tokenable_id', $user->id)->select('id'))->find($id);

        return $place !== null && $this->keys->revoke($user, [$place->key_id]) > 0;
    }

    /** Only from the panel or Telegram. False if there is nothing to decide any more. */
    public function allow(User $user, int $id): bool
    {
        $place = $this->waiting($user)->find($id);

        if ($place === null) {
            return false;
        }

        $place->update(['allowed_at' => now()]);
        $this->journal->add($user, 'key_place_allowed', ['key' => $place->key->name]);

        return true;
    }

    private function ask(Key $key, User $user, string $area, string $program): void
    {
        $place = KeyPlace::where(['key_id' => $key->id, 'area' => $area, 'program' => $program])->first();

        if ($place) {
            return;
        }

        $waiting = KeyPlace::where('key_id', $key->id)->whereNull('allowed_at');

        if ((clone $waiting)->count() >= self::MAX_WAITING) {
            (clone $waiting)->oldest('id')->first()?->delete();
        }

        $place = $this->remember($key, $area, $program, allowed: false);
        $this->journal->add($user, 'key_new_place', ['key' => $key->name]);

        $this->tell($user, $place);
    }

    private function tell(User $user, KeyPlace $place): void
    {
        if (RateLimiter::attempt("nomeat:new-place:{$user->id}", 10, fn () => true, 86400)) {
            $this->telegram->sendPlace($user, $place);
        }
    }

    private function remember(Key $key, string $area, string $program, bool $allowed): KeyPlace
    {
        return KeyPlace::updateOrCreate(['key_id' => $key->id, 'area' => $area, 'program' => $program], [
            'ip' => request()->ip(), 'agent' => mb_substr((string) request()->userAgent(), 0, 120) ?: null, 'allowed_at' => $allowed ? now() : null,
        ]);
    }
}
