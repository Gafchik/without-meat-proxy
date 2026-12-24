<?php

namespace App\Models;

use Laravel\Sanctum\PersonalAccessToken;

/** A key of one computer or program: chats of its person come in with it. */
class Key extends PersonalAccessToken
{
    protected $table = 'personal_access_tokens';

    protected function casts(): array
    {
        return ['group_ids' => 'array'];
    }
}
