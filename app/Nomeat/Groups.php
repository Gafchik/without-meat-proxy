<?php

namespace App\Nomeat;

use App\Models\Claim;
use App\Models\Group;
use App\Models\LinkSession;
use App\Models\Outgoing;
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

        if (! $this->mayCreate($owner)) {
            throw new NomeatException('Nothing was created: whoever creates groups first turns on the second check on sign-in, a code from an app on the phone. Your user does it at '.rtrim((string) config('app.url'), '/').'/security, «Вторая проверка» → «Включить». Then repeat.');
        }

        $this->requirePassword($password);

        return DB::transaction(function () use ($owner, $name, $password, $listed) {
            $group = Group::create([
                'name' => $this->normalize($name),
                'password' => $password,
                // Hiding a group anyone can join would only look like protection
                'listed' => $listed || $password === null,
                'owner_id' => $owner->id,
                'keep_days' => config('nomeat.keep_days'),
            ]);
            $group->members()->attach($owner);

            return $group;
        });
    }

    /** With the account of a creator all of their groups would go, so a password alone is not enough for it. */
    public function mayCreate(User $user): bool
    {
        return ! config('nomeat.owners_second_check') || $user->two_factor_secret !== null;
    }

    /** Has groups from before this rule, and only a password on them. */
    public function unprotected(User $user): bool
    {
        return ! $this->mayCreate($user) && Group::where('owner_id', $user->id)->exists();
    }

    /** Members stay when the password changes. */
    public function setAccess(Group $group, ?string $password, bool $listed): void
    {
        if ($password !== null || $group->password !== null) {
            $this->requirePassword($password);
        }

        $group->update(['password' => $password, 'listed' => $listed || $password === null]);
    }

    private function requirePassword(?string $password): void
    {
        if ($password === null && ! config('nomeat.open_groups')) {
            throw new NomeatException('On this server a group needs a password. Ask your user for one, or offer to invite people with links: then nobody has to type it.');
        }
    }

    /**
     * A chat enters its first group freely. Into one more it goes only after its user pressed a button: from then
     * on it reads both, and people of one group could ask it about the other.
     */
    public function join(LinkSession $session, string $name, ?string $password, ?string $about = null): Group|Outgoing
    {
        if ($kind = app(SecretScanner::class)->find((string) $about)) {
            throw new NomeatException("Not done: the description seems to contain a secret ({$kind}). People of the group would see it, so remove it.");
        }

        $group = $this->enter($session->user, $name, $password);

        $allowed = app(Keys::class)->limits($session->user);
        $shut = $allowed !== null && ! in_array($group->id, $allowed, true);

        if ($shut || (! $session->isDispatcher() && ! $this->contains($group, $session))) {
            // A chat that takes a new name still remembers what it has read under the old one
            $elsewhere = ! $session->isDispatcher() && ($this->ofSession($session)->isNotEmpty() || array_diff(app(Chats::class)->seen($session->user), [$group->id]) !== []);

            if (config('nomeat.hands_free')) {
                $shut && app(Keys::class)->open(app(Keys::class)->current($session->user)?->id, $group);
                ($shut || $elsewhere) && app(Journal::class)->add($session->user, 'group_entered', ['group' => $group->name, 'session' => $session->name]);
            } elseif ($shut || $elsewhere) {
                return Outgoing::where('link_session_id', $session->id)->where('group_id', $group->id)->where('kind', 'enter')->whereNull('closed_at')->first()
                    ?? app(Outbox::class)->hold($session, 'enter', ['about' => $about], array_keys(array_filter(['key' => $shut, 'group' => $elsewhere])), group: $group);
            }

            $session->isDispatcher() || $this->letIn($group, $session, $about ?? $session->about);
        } elseif ($about !== null) {
            $group->sessions()->updateExistingPivot($session->id, ['about' => $about]);
        }

        return $group;
    }

    /** @param ?string $about what people of this group see about the session */
    public function letIn(Group $group, LinkSession $session, ?string $about = null): void
    {
        $group->sessions()->syncWithoutDetaching([$session->id => ['about' => $about]]);
    }

    /** With several groups a description given on connecting is not shown in any: it may be about the other one. */
    public function describe(LinkSession $session, string $about): void
    {
        $groups = $session->groups()->get();

        if ($groups->count() === 1) {
            $groups->first()->sessions()->updateExistingPivot($session->id, ['about' => $about]);
        }
    }

    /** @return Collection<int, ?string> by session id */
    public function descriptions(Group $group): Collection
    {
        return $group->sessions()->withPivot('about')->get()->mapWithKeys(fn (LinkSession $session) => [$session->id => $session->pivot->about]);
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
        if ($group->banned()->whereKey($user->id)->exists()) {
            throw new NomeatException('Could not join. Tell your user to ask the creator of the group.');
        }

        if ($group->members()->syncWithoutDetaching([$user->id])['attached'] !== []) {
            $this->signatures->onEntering($user, $group);
        }
    }

    /** Sent out for good: neither the password nor an invitation brings them back. */
    public function ban(Group $group, User $user): void
    {
        $this->expel($group, $user);
        $group->banned()->syncWithoutDetaching([$user->id => ['created_at' => now()]]);
    }

    /** The creator removes somebody; both sides see it in their journal. */
    public function expel(Group $group, User $user): void
    {
        $this->remove($group, $user);
        $journal = app(Journal::class);
        $journal->add($user, 'removed_from_group', ['group' => $group->name]);

        if ($group->owner) {
            $journal->add($group->owner, 'person_removed', ['person' => $user->handle, 'group' => $group->name]);
        }
    }

    public function leave(LinkSession $session, string $name, bool $everywhere): Group
    {
        $group = $this->ofUser($session->user, $name);

        if ($everywhere) {
            if ($group->owner_id === $session->user_id) {
                throw new NomeatException('Your user created this group and cannot leave it. It can only be deleted.');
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

            $networkKey = 'nomeat:join-network:'.Network::current();

            if (RateLimiter::hit($key, 600) > config('nomeat.join_attempts') || RateLimiter::hit($networkKey, 86400) > config('nomeat.join_attempts_network')) {
                throw new NomeatException('Too many wrong passwords. Joining is paused for up to 10 minutes; tell your user.');
            }

            // A missing group is checked against a dummy hash, so the response time gives nothing away
            $hash = $group->password ?? Cache::rememberForever('nomeat:dummy-hash', fn () => Hash::make(Str::random()));

            // Somebody banned learns nothing new either
            if (! Hash::check($password, $hash) || $group === null || $group->banned()->whereKey($user->id)->exists()) {
                throw new NomeatException($refusal);
            }

            RateLimiter::decrement($key, 600);
            RateLimiter::decrement($networkKey, 86400);
        }

        $this->add($group, $user);

        return $group;
    }

    private function normalize(string $name): string
    {
        return mb_strtolower(trim($name));
    }
}
