<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A lasting group of players: own chat, no fighting each other, shared bank and storage, wars. */
class Guild extends Model
{
    /** Ranks, lowest first. */
    public const RANKS = ['member', 'officer', 'leader'];

    protected $guarded = ['id'];

    public function leader(): BelongsTo
    {
        return $this->belongsTo(Character::class, 'leader_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(Character::class)->orderBy('guild_joined_at')->orderBy('id');
    }

    public function invites(): HasMany
    {
        return $this->hasMany(GuildInvite::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(GuildItem::class);
    }

    /** Whether $rank is at least $needed (member < officer < leader). */
    public static function atLeast(?string $rank, string $needed): bool
    {
        return array_search($rank, self::RANKS, true) >= array_search($needed, self::RANKS, true) && $rank !== null;
    }
}
