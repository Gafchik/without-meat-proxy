<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** What one person decided about another. The other one never learns of it. */
#[Fillable(['user_id', 'contact_id', 'trust', 'blocked_at', 'admitted_at'])]
class Contact extends Model
{
    protected function casts(): array
    {
        return ['blocked_at' => 'datetime', 'admitted_at' => 'datetime'];
    }
}
