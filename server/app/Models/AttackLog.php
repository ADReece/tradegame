<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttackLog extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['revenge_until' => 'datetime', 'revenged_at' => 'datetime'];
    }

    /** Can the defender still strike back for this attack? */
    public function revengeOpen(): bool
    {
        return $this->revenged_at === null && $this->revenge_until?->isFuture() === true;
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
