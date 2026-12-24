<?php

namespace App\Models;

use App\Nomeat\Names;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['handle', 'name', 'password', 'is_admin', 'invited_by', 'telegram_id', 'claimed_at', 'two_factor_secret', 'recovery_codes', 'hide_presence', 'stopped_at'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'recovery_codes', 'skeleton'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory;

    public const HANDLE = '/^[\pL\pN][\pL\pN_.-]{0,39}$/u';

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_admin' => 'boolean',
            'claimed_at' => 'datetime',
            'two_factor_secret' => 'encrypted',
            'recovery_codes' => 'array',
            'hide_presence' => 'boolean',
            'stopped_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $user): void {
            $user->skeleton ??= Names::skeleton($user->handle);
        });
    }

    public function linkSessions(): HasMany
    {
        return $this->hasMany(LinkSession::class);
    }

    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(Group::class)->withPivot('signature', 'can_invite');
    }
}
