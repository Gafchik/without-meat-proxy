<?php

namespace App\Nomeat;

use App\Models\Key;
use App\Models\LinkSession;
use App\Models\User;
use Illuminate\Support\Collection;

/** Keys of a person's computers and programs. A key that is taken away stops everything that came in with it. */
class Keys
{
    public function __construct(private Journal $journal, private Waker $waker, private Presence $presence) {}

    /** @param list<int>|null $groupIds groups the key is limited to */
    public function issue(User $user, ?string $device, ?array $groupIds = null): string
    {
        $new = $user->createToken($this->deviceName($device));
        $new->accessToken->forceFill(['group_ids' => $groupIds])->save();
        $this->journal->add($user, 'key_created', ['key' => $new->accessToken->name]);

        return $new->plainTextToken;
    }

    /** The key of this request; null in the panel and in the console. */
    public function current(User $user): ?Key
    {
        $token = $user->currentAccessToken();

        return $token instanceof Key ? $token : null;
    }

    /** Every request with a key comes through here: the owner sees where it is used, and the account counts as theirs. */
    public function used(Key $key): void
    {
        $place = ['ip' => request()->ip(), 'agent' => mb_substr((string) request()->userAgent(), 0, 120) ?: null];

        if ($place !== $key->only('ip', 'agent')) {
            $key->forceFill($place);
        }

        app(People::class)->claimed($key->tokenable);
    }

    /** A key nobody has used for long is probably lost together with an old computer. */
    public function fresh(Key $key): bool
    {
        return ($key->last_used_at ?? $key->created_at)->gt(now()->subDays(config('nomeat.key_idle_days')));
    }

    /** Whether the key this session came in with still works. Sessions from before keys were remembered need any key. */
    public function alive(LinkSession $session): bool
    {
        return $session->token_id !== null
            ? Key::whereKey($session->token_id)->exists()
            : Key::where('tokenable_id', $session->user_id)->exists();
    }

    /** Listening is using too, though the loop itself does not carry the key. */
    public function listening(LinkSession $session): void
    {
        Key::whereKey($session->token_id)->update(['last_used_at' => now()]);
    }

    /** @return Collection<int, Key> */
    public function of(User $user): Collection
    {
        return Key::where('tokenable_id', $user->id)->orderByDesc('last_used_at')->orderByDesc('id')->get();
    }

    /** @param list<int>|null $ids null for all of them */
    public function revoke(User $user, ?array $ids = null): int
    {
        $keys = $this->of($user)->when($ids !== null, fn (Collection $keys) => $keys->whereIn('id', $ids));
        // Sessions without a remembered key end only with the last one
        $all = $ids === null || Key::where('tokenable_id', $user->id)->whereNotIn('id', $keys->modelKeys())->doesntExist();
        $sessions = LinkSession::where('user_id', $user->id)
            ->where(fn ($q) => $q->whereIn('token_id', $keys->modelKeys())->when($all, fn ($q) => $q->orWhereNull('token_id')))->pluck('id');

        foreach ($keys as $key) {
            $key->delete();
            $this->journal->add($user, 'key_revoked', ['key' => $key->name]);
        }

        // The socket looks at the key before it delivers anything, and closes
        $sessions->each(function (int $id): void {
            $this->presence->clear($id);
            $this->waker->wake($id);
        });

        return $keys->count();
    }

    public function purge(): int
    {
        return Key::whereRaw('coalesce(last_used_at, created_at) < ?', [now()->subDays(config('nomeat.key_idle_days'))])->delete();
    }

    private function deviceName(?string $device): string
    {
        $name = trim(preg_replace('/[^\pL\pN ._()+-]+/u', ' ', (string) $device));

        return mb_substr($name, 0, 60) ?: 'компьютер';
    }
}
