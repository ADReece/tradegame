<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Raid extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['scheduled_for' => 'datetime', 'starts_at' => 'datetime', 'ends_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    public function enemy(): BelongsTo
    {
        return $this->belongsTo(Enemy::class);
    }

    public function participants(): HasMany
    {
        return $this->hasMany(RaidParticipant::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'active' && $this->ends_at->isFuture();
    }

    public function label(): string
    {
        return config("game.raids.events.{$this->kind}.label", 'World boss');
    }

    public function isEvent(): bool
    {
        return $this->kind !== 'world';
    }
}
