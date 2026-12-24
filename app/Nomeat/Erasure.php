<?php

namespace App\Nomeat;

use App\Models\Attachment;
use App\Models\Claim;
use App\Models\Contact;
use App\Models\Group;
use App\Models\Message;
use App\Models\Note;
use App\Models\Outgoing;
use App\Models\Question;
use App\Models\SecurityEvent;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Makes things disappear for good: one message, old threads of a group, a whole account. */
class Erasure
{
    public function __construct(private Files $files, private People $people, private Journal $journal) {}

    /** Takes a message back. What the other side has read or downloaded stays with them, and nobody can change that. */
    public function recall(User $user, int $messageId): Message
    {
        $message = Message::withHeld()->with('thread')->where('sender_user_id', $user->id)->whereNull('recalled_at')->find($messageId);

        if ($message === null || in_array($message->thread->kind, ['poll', 'answer', 'notice', 'update'], true)) {
            throw new NomeatException("There is no message #{$messageId} from your user that can be taken back.");
        }

        DB::transaction(function () use ($message) {
            $this->files->erase(Attachment::where('message_id', $message->id));

            if ($message->side === 'from' && $message->thread->allMessages()->min('id') === $message->id) {
                // Without its text there is nothing left to do in a task
                $message->thread->update(['subject' => null, ...($message->thread->kind === 'task' ? ['status' => 'closed', 'waiting_user_id' => null] : [])]);
            }

            $message->update(['body' => '', 'meta' => null, 'recalled_at' => now(), 'acked_at' => $message->acked_at ?? now()]);
        });
        $this->journal->add($user, 'message_recalled', ['person' => (string) User::find($message->recipient_user_id)?->handle]);

        return $message;
    }

    /** @return int threads deleted because their group keeps them only for so long */
    public function expire(): int
    {
        return Group::whereNotNull('keep_days')->get()->sum(function (Group $group): int {
            $before = now()->subDays($group->keep_days);
            $old = Thread::where('group_id', $group->id)->where('created_at', '<', $before)
                ->whereNotIn('id', Fridge::unfinished()->select('id'))
                ->whereDoesntHave('allMessages', fn (Builder $q) => $q->where('created_at', '>=', $before));

            return $this->threads($old);
        });
    }

    /** The account and everything in it. The row stays, empty, so that nobody can take the name and pass for them. */
    public function account(User $user): void
    {
        DB::transaction(function () use ($user) {
            Group::where('owner_id', $user->id)->get()->each->delete();
            $this->files->erase(Attachment::where('user_id', $user->id));
            $this->threads(Thread::where('from_user_id', $user->id)->where('to_user_id', $user->id));

            foreach ([Claim::class, Question::class, Outgoing::class, Note::class, Contact::class, SecurityEvent::class] as $model) {
                $model::where('user_id', $user->id)->delete();
            }

            Contact::where('contact_id', $user->id)->delete();
            Outgoing::where('recipient_user_id', $user->id)->delete();
            Message::withHeld()->where('sender_user_id', $user->id)->update(['body' => '', 'meta' => null, 'sender_label' => '(deleted account)', 'sender_model' => null, 'recalled_at' => now()]);
            $user->groups()->detach();
            $user->tokens()->delete();
            $user->linkSessions()->get()->each->delete();
            $this->people->forgetLinks($user);

            if (Schema::hasTable('sessions')) {
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }

            $user->forceFill([
                'skeleton' => $this->people->buried($user->handle),
                // Not a possible handle, so nobody can register it
                'handle' => "(deleted {$user->id})",
                'name' => '(deleted account)',
                'password' => null, 'remember_token' => null, 'is_admin' => false, 'claimed_at' => $user->claimed_at ?? now(),
                'two_factor_secret' => null, 'recovery_codes' => null, 'telegram_id' => null, 'invited_by' => null, 'deleted_at' => now(),
            ])->save();
        });
    }

    /** @param Builder<Thread> $threads */
    private function threads(Builder $threads): int
    {
        $ids = $threads->pluck('threads.id');

        foreach ($ids->chunk(500) as $some) {
            $this->files->erase(Attachment::whereIn('message_id', Message::withHeld()->whereIn('thread_id', $some)->select('id')));
            Message::withHeld()->whereIn('thread_id', $some)->delete();
            Thread::whereIn('id', $some)->delete();
        }

        return $ids->count();
    }
}
