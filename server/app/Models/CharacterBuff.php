<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An elixir at work on a character until ends_at. */
class CharacterBuff extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['ends_at' => 'datetime', 'effects' => 'array'];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** @param  Builder<self>  $q */
    public function scopeActive(Builder $q): void
    {
        $q->where('ends_at', '>', now());
    }

    public function isActive(): bool
    {
        return $this->ends_at->isFuture();
    }
}
