<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['subject', 'status', 'waiting_user_id', 'auto_streak', 'from_user_id', 'from_session_id', 'to_user_id', 'to_session_id', 'kind', 'poll_thread_id', 'closes_at', 'group_id', 'held_at'])]
class Thread extends Model
{
    public const STATUSES = ['open', 'researching', 'waiting_human', 'confirmed', 'not_a_bug', 'fixed', 'accepted', 'declined', 'done', 'closed', 'shelved'];

    /** A task with one of these is over. */
    public const FINISHED = ['done', 'fixed', 'not_a_bug', 'declined', 'closed'];

    protected function casts(): array
    {
        return ['closes_at' => 'datetime', 'held_at' => 'datetime'];
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /** With those that still wait at the door. Only for a thread that the reader may see: see Wall. */
    public function allMessages(): HasMany
    {
        return $this->messages()->withoutGlobalScope(Message::LET_IN);
    }

    /** Threads with the individual recipients of a question to everyone. */
    public function questions(): HasMany
    {
        return $this->hasMany(self::class, 'poll_thread_id');
    }

    public function involves(User $user): bool
    {
        return in_array($user->id, [$this->from_user_id, $this->to_user_id], true);
    }

    /** Between two different people, i.e. allowed only while they share the group. */
    public function crossesPeople(): bool
    {
        return $this->from_user_id !== $this->to_user_id;
    }

    /** Which side ("from" or "to") the session currently holds, if any. */
    public function sideOf(LinkSession $session): ?string
    {
        return match ($session->id) {
            $this->from_session_id => 'from',
            $this->to_session_id => 'to',
            default => null,
        };
    }
}
