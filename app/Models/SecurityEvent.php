<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Something that happened to an account. Never holds the text of a message. */
#[Fillable(['user_id', 'kind', 'detail'])]
class SecurityEvent extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['detail' => 'array'];
    }
}
