<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['thread_id', 'sender_user_id', 'sender_label', 'sender_model', 'recipient_user_id', 'recipient_session_id', 'body', 'meta', 'from_human', 'side', 'delivered_at', 'acked_at', 'recalled_at'])]
class Message extends Model
{
    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'from_human' => 'boolean',
            'delivered_at' => 'datetime',
            'acked_at' => 'datetime',
            'recalled_at' => 'datetime',
        ];
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class);
    }

    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class);
    }
}
