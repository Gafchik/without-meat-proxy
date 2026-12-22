<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['user_id', 'link_session_id', 'group_id', 'repo', 'branch', 'about', 'paths', 'expires_at'])]
class Claim extends Model
{
    protected function casts(): array
    {
        return ['paths' => 'array', 'expires_at' => 'datetime'];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(LinkSession::class, 'link_session_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }
}
