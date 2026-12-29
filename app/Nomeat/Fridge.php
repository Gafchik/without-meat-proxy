<?php

namespace App\Nomeat;

use App\Models\LinkSession;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Context handed over for later. An entry lies here with the status "shelved" until its person gets to it,
 * and then any of their chats in that group takes it. It is always between two people, so nobody else can add to it
 * or read it. Several people may leave their own entries about one ticket: the AI of the recipient sees that they belong together.
 */
class Fridge
{
    public function __construct(private Wall $wall, private Presence $presence) {}

    /** @return Builder<Thread> */
    public static function unfinished(): Builder
    {
        return Thread::where('kind', 'task')->whereNotIn('status', Thread::FINISHED);
    }

    /** What the entry is about, as its author wrote it: a ticket, a link to one or a short name. */
    public static function ticket(Thread $entry): ?string
    {
        return $entry->allMessages()->oldest('id')->first()?->meta['ticket'] ?? null;
    }

    /** The same for "md-123", "MD-123" and a link to it. */
    public static function key(string $ticket): string
    {
        $link = preg_match('~^https?://~i', $ticket) === 1;

        return $link && preg_match_all('~(?<![a-z0-9])[a-z][a-z0-9_]*-\d+(?![a-z0-9])~i', (string) preg_replace('~^https?://[^/?#]*~i', '', $ticket), $found)
            ? mb_strtoupper(end($found[0]))
            : ($link ? $ticket : mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $ticket))));
    }

    /**
     * Unfinished entries about the same ticket.
     *
     * @return Collection<int, Thread>
     */
    public function about(string $ticket, User $user, bool $forMe, LinkSession $session): Collection
    {
        return $this->tasks($user, $forMe, $session)->whereNotIn('status', Thread::FINISHED)->get()
            ->filter(fn (Thread $entry) => ($other = self::ticket($entry)) !== null && self::key($other) === self::key($ticket))->values();
    }

    /**
     * Tasks for the person or from them, with those finished lately at the end. A chat gives its session
     * and sees only what belongs to its groups; the person on the site sees all of theirs.
     *
     * @return Builder<Thread>
     */
    public function tasks(User $user, bool $forMe, ?LinkSession $session = null): Builder
    {
        $tasks = Thread::with('group')->where('kind', 'task')
            ->where($forMe ? 'to_user_id' : 'from_user_id', $user->id)
            // Whoever left the group or was sent out neither gets its tasks nor learns how the others are doing
            ->where(fn (Builder $q) => $q->whereColumn('from_user_id', 'to_user_id')->orWhere(fn (Builder $q) => $q
                ->whereHas('group.members', fn (Builder $q) => $q->where('users.id', $user->id))
                ->when(! $forMe, fn (Builder $q) => $q->whereHas('group.members', fn (Builder $q) => $q->whereColumn('users.id', 'threads.to_user_id')))))
            // Somebody new has written, and the person has not let them in yet: see Door
            ->when($forMe, fn (Builder $q) => $q->where(fn (Builder $q) => $q->whereNull('held_at')->orWhere('from_user_id', $user->id)))
            ->where(fn (Builder $q) => $q->whereNotIn('status', Thread::FINISHED)->orWhere('updated_at', '>', now()->subDays(config('nomeat.finished_task_days'))))
            ->orderByRaw('case when status in ('.implode(', ', array_fill(0, count(Thread::FINISHED), '?')).') then 1 else 0 end', Thread::FINISHED)
            ->latest('id')->limit(50);

        return $session ? $this->wall->threads($tasks, $session) : $tasks;
    }

    /**
     * For the response of a tool the chat has called anyway, so it wakes nobody. No words of the senders.
     * Whatever is said here is not repeated by the other chats of the person.
     */
    public function reminder(LinkSession $session): ?string
    {
        $parts = array_filter([$this->waiting($session), $this->stuck($session)]);

        return $parts === [] ? null : implode(' ', $parts).' Do not write to your user only because of this, and do not start anything.';
    }

    /** Once a day for the same groups, and only about what has been lying for a while. */
    private function waiting(LinkSession $session): ?string
    {
        $old = $this->tasks($session->user, true, $session)->where('status', 'shelved')->where('created_at', '<', now()->subDay())->reorder()->oldest('id')->get();

        if ($old->isEmpty() || ! Cache::add("nomeat:fridge:{$session->user_id}:".md5($old->pluck('group_id')->unique()->sort()->implode(',')), true, now()->addDay())) {
            return null;
        }

        return "In the fridge of your user, waiting for more than a day: {$old->count()}, the oldest put there {$old->first()->created_at->locale('en')->diffForHumans()}. When you talk with them next and there is a pause, such as a finished piece of work, mention it in one sentence and offer to show them (list_tasks).";
    }

    /** Taken long ago and nothing has happened since: perhaps it is finished, and the author still waits for the word. */
    private function stuck(LinkSession $session): ?string
    {
        $days = config('nomeat.stuck_task_days');
        $ids = $this->tasks($session->user, true, $session)->whereNotIn('status', [...Thread::FINISHED, 'shelved', 'open'])
            ->where('updated_at', '<', now()->subDays($days))->reorder()->oldest('id')->pluck('id')
            ->filter(fn (int $id) => Cache::add("nomeat:fridge-stuck:{$id}", true, now()->addDays($days)));

        if ($ids->isEmpty()) {
            return null;
        }

        return "Taken from the fridge, but nothing has happened there for more than {$days} days: thread {$ids->implode(', ')} (list_tasks shows what it is). At the next pause ask your user in one sentence whether it is finished. If it is, call set_status with status=done, and the author sees it; if they want to do it later, status=shelved; if it is not needed, status=declined. If they are still working on it, leave it as it is.";
    }

    /** The chat gets the task with everything written there; its person has already said yes. */
    public function take(LinkSession $session, int $id): Thread
    {
        $this->wall->thread($session, $id);

        return DB::transaction(function () use ($session, $id) {
            $thread = Thread::lockForUpdate()->findOrFail($id);

            if ($thread->kind !== 'task' || $thread->to_user_id !== $session->user_id) {
                throw new NomeatException("Thread #{$id} is not a task for your user. list_tasks shows those that are.");
            }

            // The session may still hold a thread of a group that its person is no longer in
            if ($thread->crossesPeople() && ! $thread->group?->members()->whereKey($session->user_id)->exists()) {
                throw new NomeatException("Your user is no longer in the group of task #{$id}, so it cannot be taken. Tell your user.");
            }

            if (in_array($thread->status, Thread::FINISHED, true)) {
                throw new NomeatException("Task #{$id} is already finished or withdrawn (status {$thread->status}). read_thread shows what happened there. Tell your user.");
            }

            $holder = $thread->to_session_id ? LinkSession::find($thread->to_session_id) : null;

            // Two chats of one person must not do the same task
            if ($thread->status === 'accepted' && $holder && ! $holder->is($session) && $this->presence->online($holder)) {
                throw new NomeatException("Session \"{$holder->name}\" of your user is already doing task #{$id}. Tell your user; if they want it here, call move_thread and then take_task.");
            }

            $thread->update([
                'to_session_id' => $session->id,
                // Put aside by this very chat for later: a session cannot be on both sides
                'from_session_id' => $thread->from_session_id === $session->id ? null : $thread->from_session_id,
                'status' => in_array($thread->status, ['open', 'shelved'], true) ? 'accepted' : $thread->status,
            ]);
            // All of it is in the response, so nothing has to come again
            $thread->messages()->where('side', 'from')->whereNull('acked_at')->update(['recipient_session_id' => $session->id, 'acked_at' => now()]);

            return $thread;
        });
    }

    /** From the site: the one who handed it over takes it back, the other one does not want it. */
    public function putAway(User $user, int $id): void
    {
        $thread = self::unfinished()->where(fn (Builder $q) => $q->where('from_user_id', $user->id)
            ->orWhere(fn (Builder $q) => $q->where('to_user_id', $user->id)->whereNull('held_at')))->findOrFail($id);

        $thread->update(['status' => $thread->from_user_id === $user->id ? 'closed' : 'declined', 'waiting_user_id' => null]);
    }
}
