<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An enemy found while hunting. Its health carries over between fights, so a
 * wounded enemy waits for you (or for whoever comes to help) until it expires.
 */
class Encounter extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_public' => 'boolean', 'expires_at' => 'datetime'];
    }

    public function enemy(): BelongsTo
    {
        return $this->belongsTo(Enemy::class);
    }

    public function finder(): BelongsTo
    {
        return $this->belongsTo(Character::class, 'finder_id');
    }

    public function fighters(): HasMany
    {
        return $this->hasMany(EncounterFighter::class);
    }

    /** Fighters still in it (not fled). */
    public function present(): HasMany
    {
        return $this->fighters()->whereNull('left_at');
    }

    public function isLive(): bool
    {
        return $this->status === 'active' && $this->expires_at->isFuture();
    }

    public function scopeLive(Builder $q): Builder
    {
        return $q->where('status', 'active')->where('expires_at', '>', now());
    }

    public function killer(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Character::class, 'killer_id');
    }
}
