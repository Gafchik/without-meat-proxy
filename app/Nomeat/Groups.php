<?php

namespace App\Nomeat;

use App\Models\Claim;
use App\Models\Group;
use App\Models\LinkSession;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Who can see and write to whom. People belong to groups; a person joins once,
 * with the password, and after that any of their sessions may enter. Dispatchers
 * are in every group of their person, so a new member is reachable right away.
 */
class Groups
{
    public const NAME = '/^[\pL\pN][\pL\pN _.-]{0,39}$/u';

    public function __construct(private Signatures $signatures) {}

    public function create(User $owner, string $name, ?string $password, bool $listed): Group
    {
        if (Group::where('owner_id', $owner->id)->count() >= config('nomeat.max_groups')) {
            throw new NomeatException('Your user already has '.config('nomeat.max_groups').' groups, which is the limit. One of them can be deleted first.');
        }

        return DB::transaction(function () use ($owner, $name, $password, $listed) {
            $group = Group::create([
                'name' => $this->normalize($name),
                'password' => $password,
                // Hiding a group anyone can join would only look like protection
                'listed' => $listed || $password === null,
                'owner_id' => $owner->id,
            ]);
            $group->members()->attach($owner);

            return $group;
        });
    }

    /** Members stay when the password changes. */
    public function setAccess(Group $group, ?string $password, bool $listed): void
    {
        $group->update(['password' => $password, 'listed' => $listed || $password === null]);
    }

    public function join(LinkSession $session, string $name, ?string $password): Group
    {
        $group = $this->enter($session->user, $name, $password);

        if (! $session->isDispatcher()) {
            $group->sessions()->syncWithoutDetaching([$session->id]);
        }

        return $group;
    }

    /** The person becomes a member; their dispatcher is in at once, other sessions enter on request. */
    public function enter(User $user, string $name, ?string $password): Group
    {
        $name = $this->normalize($name);

        return $user->groups()->where('name', $name)->first() ?? $this->admit($user, $name, $password);
    }

    /** The only way into a group, so that a name is always checked on the way. */
    public function add(Group $group, User $user): void
    {
        if ($group->members()->syncWithoutDetaching([$user->id])['attached'] !== []) {
            $this->signatures->onEntering($user, $group);
        }
    }

    public function leave(LinkSession $session, string $name, bool $everywhere): Group
    {
        $group = $this->ofUser($session->user, $name);

        if ($everywhere) {
            if ($group->owner_id === $session->user_id) {
                throw new NomeatException('Your user created this group and cannot leave it. It can be deleted in the web panel.');
            }

            $this->remove($group, $session->user);
        } elseif ($session->isDispatcher()) {
            throw new NomeatException('The dispatcher is in every group of your user. To leave the group for good, ask your user and repeat with everywhere=true.');
        } else {
            $group->sessions()->detach($session->id);
            Claim::where('group_id', $group->id)->where('link_session_id', $session->id)->delete();
        }

        return $group;
    }

    public function remove(Group $group, User $user): void
    {
        DB::transaction(function () use ($group, $user) {
            $group->sessions()->detach($user->linkSessions()->pluck('id'));
            $group->members()->detach($user->id);
            Claim::where('group_id', $group->id)->where('user_id', $user->id)->delete();
        });
    }

    public function ofUser(User $user, string $name): Group
    {
        return $user->groups()->where('name', $this->normalize($name))->first()
            ?? throw new NomeatException("Your user is not in the group \"{$name}\". Check list_groups; to join, use join_group.");
    }

    public function owned(User $user, string $name): Group
    {
        $group = $this->ofUser($user, $name);

        return $group->owner_id === $user->id ? $group : throw new NomeatException("Only the creator of the group \"{$group->name}\" can do this, and that is not your user.");
    }

    /** The creator and the members they allowed to. */
    public function mayInvite(Group $group, User $user): bool
    {
        return $group->owner_id === $user->id
            || $group->members()->whereKey($user->id)->wherePivot('can_invite', true)->exists();
    }

    public function inviting(User $user, string $name): Group
    {
        $group = $this->ofUser($user, $name);

        return $this->mayInvite($group, $user) ? $group : throw new NomeatException("Your user may not invite people into \"{$group->name}\". Its creator can allow it, by asking their AI (allow_inviting) or on the page of the group.");
    }

    /** Leaving or being removed takes the right away together with the membership. */
    public function allowInviting(Group $group, User $member, bool $allow): void
    {
        $group->members()->updateExistingPivot($member->id, ['can_invite' => $allow]);
    }

    /** @return Collection<int, Group> */
    public function ofSession(LinkSession $session): Collection
    {
        return $session->isDispatcher()
            ? $session->user->groups()->orderBy('name')->get()
            : $session->groups()->orderBy('name')->get();
    }

    /** @return Collection<int, Group> */
    public function shared(User $one, User $other): Collection
    {
        return $one->groups()->whereRelation('members', 'users.id', $other->id)->orderBy('name')->get();
    }

    public function contains(Group $group, LinkSession $session): bool
    {
        return $session->isDispatcher()
            ? $group->members()->whereKey($session->user_id)->exists()
            : $group->sessions()->whereKey($session->id)->exists();
    }

    /** @return Collection<int, LinkSession> */
    public function sessionsIn(Group $group): Collection
    {
        return LinkSession::with('user')
            ->where(fn ($q) => $q
                ->whereRelation('groups', 'groups.id', $group->id)
                ->orWhere(fn ($q) => $q->where('name', config('nomeat.dispatcher'))->whereIn('user_id', $group->members()->select('users.id'))))
            ->orderBy('name')->get();
    }

    /** Groups the person could join: only the listed ones are ever named. */
    public function joinable(User $user): Collection
    {
        return Group::where('listed', true)->whereDoesntHave('members', fn ($q) => $q->whereKey($user->id))->orderBy('name')->get();
    }

    private function admit(User $user, string $name, ?string $password): Group
    {
        $group = Group::where('name', $name)->first();

        if ($group === null || $group->password !== null) {
            // One text for "missing" and "needs a password", so hidden groups cannot be discovered
            $refusal = "Could not join \"{$name}\": there is no such group, or the password is missing or wrong. Check the spelling (list_groups shows public ones) and ask your user for the password. Do not guess it.";

            if ($password === null || $password === '') {
                throw new NomeatException($refusal);
            }

            // Counted before the check, so parallel attempts cannot slip through
            $key = "nomeat:join:{$user->id}";

            // Kept for missing groups too, otherwise the pause would tell that a hidden group exists
            $groupKey = 'nomeat:join-group:'.hash('sha256', $name);

            if (RateLimiter::hit($key, 600) > config('nomeat.join_attempts') || RateLimiter::hit($groupKey, 600) > config('nomeat.join_attempts_group')) {
                throw new NomeatException('Too many wrong passwords. Joining is paused for up to 10 minutes; tell your user.');
            }

            // A missing group is checked against a dummy hash, so the response time gives nothing away
            $hash = $group->password ?? Cache::rememberForever('nomeat:dummy-hash', fn () => Hash::make(Str::random()));

            if (! Hash::check($password, $hash) || $group === null) {
                throw new NomeatException($refusal);
            }

            RateLimiter::decrement($key, 600);
            RateLimiter::decrement($groupKey, 600);
        }

        $this->add($group, $user);

        return $group;
    }

    private function normalize(string $name): string
    {
        return mb_strtolower(trim($name));
    }
}
