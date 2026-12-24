<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    /** Prefix for dedicated non-PvP exchange market-maker accounts (hyphenated so players can never register one). */
    public const EXCHANGE_BROKER_PREFIX = 'exchange-broker-';

    protected $fillable = ['name', 'email', 'password', 'discord_id', 'discord_username', 'discord_avatar', 'is_bot'];

    protected $hidden = ['password', 'remember_token', 'email', 'discord_id'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_bot' => 'boolean',
            'is_admin' => 'boolean',
            'muted_until' => 'datetime',
        ];
    }

    public function isMuted(): bool
    {
        return $this->muted_until !== null && $this->muted_until->isFuture();
    }

    public function isExchangeBroker(): bool
    {
        return $this->is_bot && str_starts_with((string) $this->name, self::EXCHANGE_BROKER_PREFIX);
    }

    public function scopeExchangeBroker(Builder $query): Builder
    {
        return $query->where('is_bot', true)->where('name', 'like', self::EXCHANGE_BROKER_PREFIX.'%');
    }

    public function scopeNotExchangeBroker(Builder $query): Builder
    {
        return $query->where('name', 'not like', self::EXCHANGE_BROKER_PREFIX.'%');
    }

    public function character(): HasOne
    {
        return $this->hasOne(Character::class);
    }
}
