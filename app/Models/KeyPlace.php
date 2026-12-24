<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A network and a program that a key was used from. */
#[Fillable(['key_id', 'area', 'program', 'ip', 'agent', 'allowed_at'])]
class KeyPlace extends Model
{
    protected function casts(): array
    {
        return ['allowed_at' => 'datetime'];
    }

    public function key(): BelongsTo
    {
        return $this->belongsTo(Key::class);
    }
}
