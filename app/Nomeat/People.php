<?php

namespace App\Nomeat;

use App\Models\Group;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Adding people and managing their access. Whoever added a person helps them in and manages the account until
 * they have come in themselves. After that the account is theirs alone, and the others can only stop sharing groups.
 */
class People
{
    public function __construct(private Groups $groups, private Signatures $signatures, private Keys $keys, private Journal $journal, private Contacts $contacts) {}

    /** @return Collection<int, array<string, mixed>> the viewer, people they added and people they share a group with */
    public function visibleTo(User $me): Collection
    {
        $mine = $me->groups()->pluck('groups.id');

        return User::query()
            ->where(fn (Builder $q) => $q
                ->whereKey($me->id)
                // Without a common group, somebody who is on their own now is a stranger again
                ->orWhere(fn (Builder $q) => $q->where('invited_by', $me->id)->whereNull('claimed_at'))
                ->orWhereHas('groups', fn (Builder $q) => $q->whereKey($mine)))
            ->with(['groups' => fn ($q) => $q->whereKey($mine)->orderBy('name')])
            ->withCount('tokens')->orderBy('handle')->get()
            ->map(fn (User $user) => [
                'id' => $user->id,
                'handle' => $user->handle,
                'name' => $user->is($me) || $this->manages($me, $user) ? $user->name : $this->signatures->seenBy($me, $user),
                'groups' => $user->groups->pluck('name'),
                'is_me' => $user->is($me),
                'is_mine' => $this->manages($me, $user),
                'trust' => $user->is($me) ? null : $this->contacts->trust($me, $user),
                'blocked' => ! $user->is($me) && $this->contacts->blocked($me, $user),
                // How somebody else is set up is not this viewer's business
                ...($user->is($me) || $this->manages($me, $user) ? [
                    'is_admin' => $user->is_admin,
                    'connected' => $user->tokens_count > 0,
                ] : []),
            ]);
    }

    /** @param list<int> $groupIds groups of the person who adds */
    public function add(User $by, string $handle, ?string $name, array $groupIds): User
    {
        // Accounts that somebody else made would otherwise make more and more of them
        $most = config($by->invited_by === null ? 'nomeat.max_invited' : 'nomeat.max_invited_by_invited');

        if (User::where('invited_by', $by->id)->count() >= $most) {
            throw new NomeatException('Your user has already added '.$most.' people, which is the limit. Others can register on the site themselves.');
        }

        $name = trim((string) $name) ?: $handle;

        if ($name !== $handle && $this->signatures->shape($name) !== null) {
            throw new NomeatException('The name to show: up to 60 characters; letters of one alphabet, digits, spaces and , . & + _ -, starting with a letter or digit, and not a name of the server.');
        }

        // Accounts made this way count as registrations of the server too
        if (RateLimiter::hit('panel-register', 86400) > config('nomeat.registrations_per_day')) {
            throw new NomeatException('Too many new accounts were made on this server today. Try again tomorrow.');
        }

        return DB::transaction(function () use ($by, $handle, $name, $groupIds) {
            $user = User::create(['handle' => $handle, 'name' => $name, 'invited_by' => $by->id]);
            Group::findMany($groupIds)->each(fn (Group $group) => $this->groups->add($group, $user));

            return $user;
        });
    }

    /** One limit for every way in: otherwise an invitation would be a way around the one on the site. */
    public function countRegistration(): void
    {
        if (RateLimiter::hit('panel-register:'.Network::current(), 3600) > config('nomeat.registrations_per_address')
            || RateLimiter::hit('panel-register', 86400) > config('nomeat.registrations_per_day')) {
            throw new NomeatException('Nothing has been done, the link still works. Too many new accounts were made from this network or on this server. Try again later.');
        }
    }

    /** @return 'format'|'mixed'|'reserved'|'taken'|null what is wrong with a handle for somebody new */
    public function handleProblem(string $handle): ?string
    {
        return match (true) {
            preg_match(User::HANDLE, $handle) !== 1 => 'format',
            Names::mixed($handle) => 'mixed',
            Names::reserved($handle) => 'reserved',
            // The handle of a deleted account stays taken too, only nobody can read it any more
            User::whereIn('skeleton', [Names::skeleton($handle), $this->buried($handle)])->exists() => 'taken',
            default => null,
        };
    }

    /** What is left of a handle when its account is deleted: enough to keep others from taking it. */
    public function buried(string $handle): string
    {
        return 'x:'.hash_hmac('sha256', Names::skeleton($handle), config('app.key'));
    }

    /** Whoever added a person may set the account up again, but only until the person has come in. */
    public function manages(User $by, User $user): bool
    {
        return $user->invited_by === $by->id && $user->claimed_at === null;
    }

    /** Same answer for "missing", "added by someone else" and "on their own now", so people cannot be probed. */
    public function managed(User $by, string $handle): User
    {
        return User::where('invited_by', $by->id)->whereNull('claimed_at')->where('handle', $handle)->first()
            ?? throw new NomeatException("Your user cannot manage \"{$handle}\". That is possible only for people your user added, and only until they come in themselves: after that the account is theirs alone. To stop sharing a group with somebody, use remove_from_group; whoever lost access restores it with a spare code or through whoever runs the server.");
    }

    /** The person came in: set a password, or their chat used the key. */
    public function claimed(User $user): void
    {
        if ($user->claimed_at === null) {
            $user->update(['claimed_at' => now()]);
        }
    }

    /** Shown once on the page behind a connect link; never given to Claude. */
    public function command(string $key): string
    {
        return "claude mcp add --scope user --transport http nomeat {$this->mcpUrl()} --header \"Authorization: Bearer {$key}\"";
    }

    public function mcpUrl(): string
    {
        return rtrim(config('app.url'), '/').'/mcp';
    }

    /** For one's own next computer the other keys go on working; for somebody being set up a lost key should not. */
    public function newLink(User $by, User $user, ?Group $group = null, bool $all = false): string
    {
        if (! $user->is($by)) {
            $this->keys->revoke($user);
        }

        $this->journal->add($by, 'link_created', $user->is($by) ? [] : ['for' => $user->handle]);

        // One group unless its person asked for more. Whoever was added gets a key for the groups they were added to
        $only = $user->is($by) ? ($all || $group === null ? [] : [$group->id]) : $user->groups()->pluck('groups.id')->all();

        return $this->connectLink($user, $group, $only);
    }

    /**
     * One-time link that connects nomeat. A newer link replaces the older one.
     *
     * @param  list<int>  $only  the key will open only these groups; empty: all
     */
    public function connectLink(User $user, ?Group $group = null, array $only = []): string
    {
        $code = Str::random(48);
        $until = now()->addHours(config('nomeat.setup_hours'));
        Cache::put($this->linkKey($code), $user->id, $until);
        Cache::put($this->latestKey($user), $this->linkKey($code), $until);
        Cache::put($this->linkKey($code).':group', $group?->id, $until);
        Cache::put($this->linkKey($code).':only', $only, $until);

        return url("/connect/{$code}");
    }

    public function linkOwner(string $code): ?User
    {
        $user = User::find(Cache::get($this->linkKey($code)));

        return $user && Cache::get($this->latestKey($user)) === $this->linkKey($code) ? $user : null;
    }

    /** The group the link leads to, while the person is still in it. */
    public function linkGroup(string $code): ?Group
    {
        return $this->linkOwner($code)?->groups()->find(Cache::get($this->linkKey($code).':group'));
    }

    /** Gives the key out once. */
    public function useLink(string $code, ?string $device = null): ?string
    {
        $user = $this->linkOwner($code);
        $only = Cache::get($this->linkKey($code).':only', []);
        // Links made before the update keep true here
        $only = is_array($only) ? $only : ($only ? [Cache::get($this->linkKey($code).':group')] : []);
        $open = $only === [] ? null : $user?->groups()->whereKey($only)->pluck('groups.id')->all();

        // The person has left the groups meanwhile: a limited key must not turn into an unlimited one
        if (! $user || $open === [] || Cache::pull($this->linkKey($code)) === null) {
            return null;
        }

        return $this->keys->issue($user, $device, $open);
    }

    public function forgetLinks(User $user): void
    {
        Cache::forget($this->latestKey($user));
    }

    /** For whoever runs the server, and for people who have not come in yet. */
    public function revokePanel(User $user): void
    {
        // Not null: without any password a person may get their own link to the panel
        $user->update(['is_admin' => false, 'password' => Str::random(40)]);
    }

    /** The person's messages stay in other people's threads, so the account itself is kept. */
    public function disconnect(User $user): void
    {
        $this->keys->revoke($user);
        DB::transaction(function () use ($user) {
            $user->update(['is_admin' => false, 'password' => Str::random(40), 'telegram_id' => null]);
            $user->groups()->get()->reject(fn (Group $group) => $group->owner_id === $user->id)->each(fn (Group $group) => $this->groups->remove($group, $user));
        });
        $this->forgetLinks($user);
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
