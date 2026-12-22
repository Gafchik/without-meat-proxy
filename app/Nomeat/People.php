<?php

namespace App\Nomeat;

use App\Models\Group;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Adding people and managing their access. A person is managed only by whoever added them. */
class People
{
    public function __construct(private Groups $groups, private Signatures $signatures) {}

    /** @return Collection<int, array<string, mixed>> the viewer, people they added and people they share a group with */
    public function visibleTo(User $me): Collection
    {
        $mine = $me->groups()->pluck('groups.id');

        return User::query()
            ->where(fn (Builder $q) => $q
                ->whereKey($me->id)
                ->orWhere('invited_by', $me->id)
                ->orWhereHas('groups', fn (Builder $q) => $q->whereKey($mine)))
            ->with(['groups' => fn ($q) => $q->whereKey($mine)->orderBy('name')])
            ->withCount('tokens')->orderBy('handle')->get()
            ->map(fn (User $user) => [
                'id' => $user->id,
                'handle' => $user->handle,
                'name' => $this->manages($me, $user) ? $user->name : $this->signatures->seenBy($me, $user),
                'groups' => $user->groups->pluck('name'),
                'is_me' => $user->is($me),
                'is_mine' => $user->invited_by === $me->id,
                // How somebody else's guest is set up is not this viewer's business
                ...($this->manages($me, $user) ? [
                    'is_admin' => $user->is_admin,
                    'connected' => $user->tokens_count > 0,
                ] : []),
            ]);
    }

    /** @param list<int> $groupIds groups of the person who adds */
    public function add(User $by, string $handle, ?string $name, array $groupIds): User
    {
        return DB::transaction(function () use ($by, $handle, $name, $groupIds) {
            $user = User::create(['handle' => $handle, 'name' => $name ?? $handle, 'invited_by' => $by->id]);
            $user->groups()->attach($groupIds);

            return $user;
        });
    }

    /** Shown once in the panel and on the page behind a connect link; never given to Claude. */
    public function command(User $user): string
    {
        $token = $user->createToken('claude')->plainTextToken;
        $url = rtrim(config('app.url'), '/').'/mcp';

        return "claude mcp add --scope user --transport http nomeat {$url} --header \"Authorization: Bearer {$token}\"";
    }

    /** A lost key should stop working, but one's own open chats must not. */
    public function revokeKeys(User $by, User $user): void
    {
        if (! $user->is($by)) {
            $user->tokens()->delete();
        }
    }

    /** One-time link to a page with the command. A newer link replaces the older one. */
    public function connectLink(User $user): string
    {
        $code = Str::random(48);
        Cache::put($this->linkKey($code), $user->id, now()->addHours(config('nomeat.setup_hours')));
        Cache::put($this->latestKey($user), $this->linkKey($code), now()->addHours(config('nomeat.setup_hours')));

        return url("/connect/{$code}");
    }

    public function linkOwner(string $code): ?User
    {
        $user = User::find(Cache::get($this->linkKey($code)));

        return $user && Cache::get($this->latestKey($user)) === $this->linkKey($code) ? $user : null;
    }

    public function useLink(string $code): ?string
    {
        $user = $this->linkOwner($code);

        return $user && Cache::pull($this->linkKey($code)) !== null ? $this->command($user) : null;
    }

    public function revokePanel(User $user): void
    {
        $user->update(['is_admin' => false, 'password' => null]);
    }

    /** The person's messages stay in other people's threads, so the account itself is kept. */
    public function disconnect(User $user): void
    {
        DB::transaction(function () use ($user) {
            $user->tokens()->delete();
            $user->update(['is_admin' => false, 'password' => null, 'telegram_id' => null]);
            $user->groups()->get()->reject(fn (Group $group) => $group->owner_id === $user->id)->each(fn (Group $group) => $this->groups->remove($group, $user));
        });
        Cache::forget($this->latestKey($user));
    }

    private function manages(User $me, User $user): bool
    {
        return $user->is($me) || $user->invited_by === $me->id;
    }

    private function linkKey(string $code): string
    {
        return 'nomeat:connect:'.hash('sha256', $code);
    }

    private function latestKey(User $user): string
    {
        return "nomeat:connect-latest:{$user->id}";
    }
}
