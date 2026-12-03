<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EncounterFighter extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['left_at' => 'datetime', 'seen_at' => 'datetime', 'result' => 'array'];
    }

    public function encounter(): BelongsTo
    {
        return $this->belongsTo(Encounter::class);
    }

    public function character(): BelongsTo
    {
        return $this->belongsTo(Character::class);
    }
}
