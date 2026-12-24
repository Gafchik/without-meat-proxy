<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Something everybody in a group should know. Never edited, only added and removed. */
#[Fillable(['group_id', 'user_id', 'text', 'approved_at'])]
class Note extends Model
{
    protected function casts(): array
    {
        return ['approved_at' => 'datetime'];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }
}
