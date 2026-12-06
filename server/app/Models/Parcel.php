<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Silver and/or an item sent to a player with a notification, waiting for them to collect it. */
class Parcel extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['collected_at' => 'datetime'];
    }

    public function character(): BelongsTo
    {
        return $this->belongsTo(Character::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(ChatMessage::class, 'chat_message_id');
    }

    public function scopeWaiting(Builder $q): Builder
    {
        return $q->whereNull('collected_at');
    }
}
