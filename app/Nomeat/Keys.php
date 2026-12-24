<?php

namespace App\Nomeat;

use App\Models\Group;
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

    /**
     * Groups that the key of this request opens; null when it stands in the way of nothing. Whoever could not
     * press the button that opens more is not limited: they would have no way out.
     *
     * @return list<int>|null
     */
    public function limits(User $user): ?array
    {
        $allowed = $this->current($user)?->group_ids;

        return $allowed !== null && $this->canDecide($user) && $user->groups()->whereKeyNot($allowed)->exists() ? $allowed : null;
    }

    /** Whether the person can press a button at all: on the site or in Telegram. */
    public function canDecide(User $user): bool
    {
        return ($user->password !== null && $user->is_admin) || (config('nomeat.telegram_token') && $user->telegram_id !== null);
    }

    /** One more group for a limited key, after its person said so. */
    public function open(?int $id, Group $group): void
    {
        $key = Key::find($id);

        if ($key && $key->group_ids !== null && ! in_array($group->id, $key->group_ids, true)) {
            $key->forceFill(['group_ids' => [...$key->group_ids, $group->id]])->save();
        }
    }

    /** Only from the panel: the key opens everything its person has. */
    public function openAll(User $user, int $id): bool
    {
        $key = Key::where('tokenable_id', $user->id)->whereNotNull('group_ids')->find($id);
        $key?->forceFill(['group_ids' => null])->save();
        $key && $this->journal->add($user, 'key_opened', ['key' => $key->name]);

        return $key !== null;
    }

    /** Whether the person has chats, and none of their keys opens this group. */
    public function shut(User $user, Group $group): bool
    {
        $keys = $this->of($user);

        return $keys->isNotEmpty() && $keys->every(fn (Key $key) => $key->group_ids !== null && ! in_array($group->id, $key->group_ids, true));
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
