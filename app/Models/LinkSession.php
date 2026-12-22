<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A named Claude session, e.g. "женя/дежурный". */
#[Fillable(['user_id', 'name', 'about', 'is_public', 'key_hash', 'last_seen_at'])]
#[Hidden(['key_hash'])]
class LinkSession extends Model
{
    protected function casts(): array
    {
        return ['is_public' => 'boolean', 'last_seen_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function label(): string
    {
        return $this->user->handle.'/'.$this->name;
    }

    public function isDispatcher(): bool
    {
        return $this->name === config('nomeat.dispatcher');
    }
}
