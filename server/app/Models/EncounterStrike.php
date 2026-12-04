<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One bout in a hunt encounter: who fought, how it went, and what their allies dealt alongside them. */
class EncounterStrike extends Model
{
    public const UPDATED_AT = null;

    /** Bouts shown in an encounter's live log. */
    public const FEED = 30;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['allies' => 'array'];
    }

    public function character(): BelongsTo
    {
        return $this->belongsTo(Character::class);
    }

    /** The newest bouts in $encounter, newest first. */
    public static function feed(Encounter $encounter): array
    {
        return self::with('character.user')->where('encounter_id', $encounter->id)->orderByDesc('id')->limit(self::FEED)->get()
            ->map->entry()->all();
    }

    public function entry(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->character?->name(),
            'outcome' => $this->outcome,
            'rounds' => (int) $this->rounds,
            'damage' => (int) $this->damage,
            'taken' => (int) $this->taken,
            'allies' => $this->allies ?? [],
            'at' => $this->created_at?->toIso8601String(),
        ];
    }
}
