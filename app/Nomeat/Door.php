<?php

namespace App\Nomeat;

use App\Models\Message;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What somebody new writes first does not reach the AI of a person, so it cannot talk it into anything. The
 * person looks at it themselves and lets the other one in or not. No tool does this.
 */
class Door
{
    public function __construct(private Contacts $contacts, private Waker $waker, private Telegram $telegram, private Journal $journal) {}

    public function open(User $user, User $from): bool
    {
        return $user->is($from) || $this->contacts->hears($user, $from);
    }

    /** So many wait already that one more says nothing new. */
    public function crowded(User $user, User $from): bool
    {
        return ! $this->open($user, $from) && $this->held($user, $from)->count() >= config('nomeat.before_answer');
    }

    /** Called with the first message of a thread that waits. Only the first one of a person makes itself known. */
    public function knocked(Message $message): void
    {
        $user = User::findOrFail($message->recipient_user_id);
        $from = User::findOrFail($message->sender_user_id);

        if ($this->held($user, $from)->count() > 1) {
            return;
        }

        $group = $message->thread->group;
        // For a chat of the same group: another one must not learn who is there
        $notice = Thread::create(['kind' => 'notice', 'status' => 'closed', 'group_id' => $group?->id, 'from_user_id' => $user->id, 'to_user_id' => $user->id, 'to_session_id' => $message->recipient_session_id]);
        $notice->messages()->create([
            'sender_user_id' => $user->id,
            'sender_label' => 'nomeat',
            'recipient_user_id' => $user->id,
            'recipient_session_id' => $message->recipient_session_id,
            // Only the handle: neither the text nor the subject may get to the AI yet
            'body' => "New person: {$from->handle}",
            'side' => 'from',
        ]);

        DB::afterCommit(function () use ($message, $user, $from): void {
            $this->waker->wake($message->recipient_session_id);
            $this->telegram->sendKnock($user, $from, $message);
        });
    }

    /** @return Collection<int, Collection<int, Message>> messages that wait at the door, by the id of who wrote them */
    public function waiting(User $user): Collection
    {
        return Message::withHeld()->with('thread.group', 'attachments')->whereNotNull('held_at')->where('recipient_user_id', $user->id)
            ->whereNull('recalled_at')->oldest('id')->limit(200)->get()->groupBy('sender_user_id')
            ->reject(fn (Collection $messages, int $id) => $this->contacts->blocked($user, User::findOrFail($id)));
    }

    /** @return int how many messages went through */
    public function letIn(User $user, User $from): int
    {
        if (! $this->contacts->hears($user, $from)) {
            $this->contacts->admit($user, $from);
            $this->journal->add($user, 'let_in', ['person' => $from->handle]);
        }

        [$count, $sessions] = DB::transaction(function () use ($user, $from) {
            $count = 0;
            $sessions = [];

            foreach (Thread::whereNotNull('held_at')->where('to_user_id', $user->id)->where('from_user_id', $from->id)->lockForUpdate()->get() as $thread) {
                // Meanwhile the chat it was for may be gone, or another one stands in for it
                $count += $thread->allMessages()->whereNotNull('held_at')->update(['held_at' => null, 'recipient_session_id' => $thread->to_session_id]);
                $thread->update(['held_at' => null]);
                $sessions[] = $thread->to_session_id;
            }

            return [$count, $sessions];
        });

        DB::afterCommit(fn () => array_map($this->waker->wake(...), array_unique($sessions)));

        return $count;
    }

    private function held(User $user, User $from): mixed
    {
        return Message::withHeld()->whereNotNull('held_at')->where('recipient_user_id', $user->id)->where('sender_user_id', $from->id);
    }
}
