<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A character away on an expedition (see ExpeditionService). */
class Expedition extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['ends_at' => 'datetime', 'returned_at' => 'datetime', 'rewards' => 'array'];
    }

    public function character(): BelongsTo
    {
        return $this->belongsTo(Character::class);
    }

    public function isBack(): bool
    {
        return $this->ends_at->isPast();
    }
}
