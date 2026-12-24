<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable(['name', 'password', 'listed', 'owner_id', 'keep_days'])]
#[Hidden(['password'])]
class Group extends Model
{
    protected function casts(): array
    {
        return ['listed' => 'boolean', 'password' => 'hashed'];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('signature', 'can_invite');
    }

    /** People who may not come back, whatever password or invitation they have. */
    public function banned(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'group_bans');
    }

    /** Sessions that entered explicitly. Dispatchers are in all groups of their person and are not stored. */
    public function sessions(): BelongsToMany
    {
        return $this->belongsToMany(LinkSession::class);
    }
}
