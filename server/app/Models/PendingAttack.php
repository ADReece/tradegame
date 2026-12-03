<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An attack in its counter window, then its settled result. */
class PendingAttack extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['resolves_at' => 'datetime', 'countered_at' => 'datetime', 'resolved_at' => 'datetime', 'shield_dropped' => 'boolean', 'result' => 'array'];
    }

    public function scopeOpen(Builder $q): void
    {
        $q->whereNull('resolved_at');
    }

    public function attacker(): BelongsTo
    {
        return $this->belongsTo(Character::class, 'attacker_id');
    }

    public function defender(): BelongsTo
    {
        return $this->belongsTo(Character::class, 'defender_id');
    }
}
