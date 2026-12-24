<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** A named session of Claude or another AI, e.g. "женя/дежурный". */
#[Fillable(['user_id', 'name', 'about', 'model', 'key_hash', 'token_id', 'last_seen_at', 'notes_seen'])]
#[Hidden(['key_hash'])]
class LinkSession extends Model
{
    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime', 'notes_seen' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Stored groups only; see Groups::ofSession for what counts, dispatchers included. */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(Group::class);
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
