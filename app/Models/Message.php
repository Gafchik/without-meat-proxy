<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['thread_id', 'sender_user_id', 'sender_label', 'sender_model', 'recipient_user_id', 'recipient_session_id', 'body', 'meta', 'from_human', 'side', 'delivered_at', 'acked_at', 'recalled_at', 'held_at'])]
class Message extends Model
{
    /** What waits at the door of its reader is not found by any query that does not ask for it, see Door. */
    public const LET_IN = 'let_in';

    protected static function booted(): void
    {
        static::addGlobalScope(self::LET_IN, fn (Builder $query) => $query->whereNull('messages.held_at'));
    }

    /** @return Builder<self> */
    public static function withHeld(): Builder
    {
        return static::withoutGlobalScope(self::LET_IN);
    }

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'from_human' => 'boolean',
            'delivered_at' => 'datetime',
            'acked_at' => 'datetime',
            'recalled_at' => 'datetime',
            'held_at' => 'datetime',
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
