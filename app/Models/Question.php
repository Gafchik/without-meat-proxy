<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A decision a Claude is waiting for from its own user. */
#[Fillable(['user_id', 'link_session_id', 'thread_id', 'text', 'options', 'answer', 'answered_via', 'closed_at', 'used_at', 'telegram_message_id'])]
class Question extends Model
{
    protected function casts(): array
    {
        return ['options' => 'array', 'closed_at' => 'datetime', 'used_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(LinkSession::class, 'link_session_id');
    }
}
