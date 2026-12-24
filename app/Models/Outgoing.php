<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A call of an AI that waits until its own user presses a button. */
#[Fillable(['user_id', 'link_session_id', 'kind', 'recipient_user_id', 'group_id', 'thread_id', 'payload', 'reasons', 'outcome', 'message_id', 'telegram_message_id', 'closed_at'])]
class Outgoing extends Model
{
    protected $table = 'outgoing';

    protected function casts(): array
    {
        return ['payload' => 'array', 'reasons' => 'array', 'closed_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_user_id');
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(LinkSession::class, 'link_session_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    public function files(): HasMany
    {
        return $this->hasMany(Attachment::class);
    }
}
