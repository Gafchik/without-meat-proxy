<?php

namespace App\Nomeat;

use App\Models\Group;
use App\Models\LinkSession;
use App\Models\Thread;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Keeps the groups of one person apart. A chat sees only what belongs to the groups it entered, so nobody
 * in one group can talk it into telling about another: it has nothing to tell.
 */
class Wall
{
    public function __construct(private Groups $groups) {}

    /**
     * Threads the session may read: those it takes part in, those of its groups, and those between
     * sessions of its own user that work for nothing it does not see itself.
     *
     * @param  Builder<Thread>  $threads
     * @return Builder<Thread>
     */
    public function threads(Builder $threads, LinkSession $session): Builder
    {
        $me = $session->user_id;
        $inside = $this->sessionsInside($session)->modelKeys();

        return $threads
            ->where(fn (Builder $q) => $q->where('from_user_id', $me)->orWhere('to_user_id', $me))
            // Somebody new has written, and the person has not let them in yet: see Door
            ->where(fn (Builder $q) => $q->whereNull('held_at')->orWhere('from_user_id', $me))
            ->where(fn (Builder $q) => $q
                ->where('from_session_id', $session->id)->orWhere('to_session_id', $session->id)
                ->orWhereIn('group_id', $this->groups->ofSession($session)->modelKeys())
                ->orWhere(fn (Builder $q) => $q->whereNull('group_id')->where('from_user_id', $me)->where('to_user_id', $me)
                    ->where(fn (Builder $q) => $q->whereNull('from_session_id')->orWhereIn('from_session_id', $inside))
                    ->where(fn (Builder $q) => $q->whereNull('to_session_id')->orWhereIn('to_session_id', $inside)))
                // Threads of a deleted group have nowhere else to be found
                ->when($session->isDispatcher(), fn (Builder $q) => $q->orWhereNull('group_id')));
    }

    /** Same answer for "missing", "not yours" and "another group", so ids cannot be probed. */
    public function thread(LinkSession $session, int $id): Thread
    {
        return $this->threads(Thread::query(), $session)->find($id)
            ?? throw new NomeatException("Thread #{$id} is not visible to session \"{$session->name}\": it does not exist, or belongs to a group this session is not in. If your user wants it, they open a chat that is in that group.");
    }

    /**
     * Sessions of the same person whose groups this one is in as well, itself included.
     *
     * @return Collection<int, LinkSession>
     */
    public function sessionsInside(LinkSession $session): Collection
    {
        $mine = $this->groups->ofSession($session)->modelKeys();

        return $session->user->linkSessions()->with('user')->orderBy('name')->get()
            ->filter(fn (LinkSession $other) => $other->is($session) || $this->outside($other, $mine)->isEmpty())->values();
    }

    /**
     * Groups of a session that are not among the given ones.
     *
     * @param  list<int>  $groupIds
     * @return Collection<int, Group>
     */
    public function outside(LinkSession $session, array $groupIds): Collection
    {
        return $this->groups->ofSession($session)->whereNotIn('id', $groupIds)->values();
    }

    /** A group that this session is in; the rest are not named. */
    public function group(LinkSession $session, string $name): Group
    {
        return $this->groups->ofSession($session)->firstWhere('name', mb_strtolower(trim($name)))
            ?? throw new NomeatException("Session \"{$session->name}\" is not in the group \"{$name}\". If your user wants it there, use join_group.");
    }
}
