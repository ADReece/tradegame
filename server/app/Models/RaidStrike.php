<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One strike on a raid or world boss: who, how hard, what came back. */
class RaidStrike extends Model
{
    public const UPDATED_AT = null;

    /** Strikes shown in a raid's live log. */
    public const FEED = 30;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['dodged' => 'boolean', 'felled' => 'boolean'];
    }

    public function character(): BelongsTo
    {
        return $this->belongsTo(Character::class);
    }

    public function enemy(): BelongsTo
    {
        return $this->belongsTo(Enemy::class);
    }

    /** The newest strikes on $raid, newest first. */
    public static function feed(Raid $raid): array
    {
        return self::with('character.user', 'enemy')->where('raid_id', $raid->id)->orderByDesc('id')->limit(self::FEED)->get()
            ->map->entry()->all();
    }

    public function entry(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->character?->name(),
            'boss' => $this->enemy?->name,
            'damage' => (int) $this->damage,
            'crits' => (int) $this->crits,
            'taken' => (int) $this->taken,
            'dodged' => $this->dodged,
            'felled' => $this->felled,
            'at' => $this->created_at?->toIso8601String(),
        ];
    }
}
