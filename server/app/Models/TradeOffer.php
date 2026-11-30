<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TradeOffer extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'resolved_at' => 'datetime'];
    }

    public function from(): BelongsTo
    {
        return $this->belongsTo(Character::class, 'from_id');
    }

    public function to(): BelongsTo
    {
        return $this->belongsTo(Character::class, 'to_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(TradeOfferItem::class);
    }

    public function give()
    {
        return $this->lines->where('side', 'give')->values();
    }

    public function want()
    {
        return $this->lines->where('side', 'want')->values();
    }

    public function isPending(): bool
    {
        return $this->status === 'pending' && $this->expires_at->isFuture();
    }
}
