<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['subject', 'status', 'waiting_user_id', 'auto_streak', 'from_user_id', 'from_session_id', 'to_user_id', 'to_session_id'])]
class Thread extends Model
{
    public const STATUSES = ['open', 'researching', 'waiting_human', 'confirmed', 'not_a_bug', 'fixed', 'closed'];

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    public function involves(User $user): bool
    {
        return in_array($user->id, [$this->from_user_id, $this->to_user_id], true);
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
