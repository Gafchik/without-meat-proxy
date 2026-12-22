<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['user_id', 'message_id', 'name', 'size', 'uploaded_at', 'purged_at'])]
class Attachment extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return ['uploaded_at' => 'datetime', 'purged_at' => 'datetime'];
    }

    public function path(): string
    {
        return 'files/'.$this->id;
    }
}
