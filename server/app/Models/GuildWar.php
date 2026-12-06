<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One guild declared war on another: PvP wins between their members score until it ends. */
class GuildWar extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['ends_at' => 'datetime', 'surrendered' => 'boolean'];

    public function attacker(): BelongsTo
    {
        return $this->belongsTo(Guild::class, 'attacker_id');
    }

    public function defender(): BelongsTo
    {
        return $this->belongsTo(Guild::class, 'defender_id');
    }

    public function winner(): BelongsTo
    {
        return $this->belongsTo(Guild::class, 'winner_id');
    }

    /** Wars still being fought: not ended, and not past their deadline. */
    public function scopeActive(Builder $q): Builder
    {
        return $q->where('status', 'active')->where('ends_at', '>', now());
    }

    /** Wars a guild is in, either side. */
    public function scopeInvolving(Builder $q, int $guildId): Builder
    {
        return $q->where(fn ($w) => $w->where('attacker_id', $guildId)->orWhere('defender_id', $guildId));
    }

    /** The active war between two guilds, if any. */
    public static function between(?int $a, ?int $b): ?self
    {
        if (! $a || ! $b || $a === $b) {
            return null;
        }

        return static::active()->where(fn ($q) => $q->where(['attacker_id' => $a, 'defender_id' => $b])->orWhere(fn ($q) => $q->where(['attacker_id' => $b, 'defender_id' => $a])))->first();
    }
}
