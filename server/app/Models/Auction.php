<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Auction extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['ends_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(Character::class, 'seller_id');
    }

    public function highBidder(): BelongsTo
    {
        return $this->belongsTo(Character::class, 'high_bidder_id');
    }

    public function scopeOpen(Builder $q): Builder
    {
        return $q->where('status', 'open')->where('ends_at', '>', now());
    }

    public function isOpen(): bool
    {
        return $this->status === 'open' && $this->ends_at->isFuture();
    }

    /** Whether part of the stack can be bought on its own: consumables, a few at a time. */
    public function isSplittable(): bool
    {
        return $this->item?->slotEnum() === \App\Enums\Slot::Consumable;
    }

    /** Lowest bid accepted next. */
    public function minimumBid(): int
    {
        return $this->current_bid === null ? (int) $this->starting_bid : (int) $this->current_bid + 1;
    }
}
