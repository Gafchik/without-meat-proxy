<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['user_id', 'message_id', 'outgoing_id', 'name', 'size', 'uploaded_at', 'purged_at', 'risks'])]
class Attachment extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return ['uploaded_at' => 'datetime', 'purged_at' => 'datetime', 'risks' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class)->withoutGlobalScope(Message::LET_IN);
    }

    public function path(): string
    {
        return 'files/'.$this->id;
    }
}
