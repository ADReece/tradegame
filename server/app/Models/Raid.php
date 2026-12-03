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
        return ['scheduled_for' => 'datetime', 'starts_at' => 'datetime', 'ends_at' => 'datetime', 'ended_at' => 'datetime', 'stages' => 'array'];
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

    /** The raid's place, for an event ("Barrowdeep"); null for the world boss. */
    public function tierName(): ?string
    {
        return $this->tier ? config("game.raids.tiers.{$this->tier}.name") : null;
    }

    /** "Daily raid: Barrowdeep (levels 1-20)", or just the label. */
    public function title(): string
    {
        if (! $this->tier) {
            return $this->label();
        }
        $t = config("game.raids.tiers.{$this->tier}");

        return "{$this->label()}: {$t['name']} (levels {$t['min']}–{$t['max']})";
    }

    /** How many bosses the raid has (1 for the world boss). */
    public function stageCount(): int
    {
        return max(1, count($this->stages ?? []));
    }

    public function isLastStage(): bool
    {
        return $this->stage >= $this->stageCount() - 1;
    }
}
