<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What one bot turn did (and what the game refused), for the admin Bots page. */
class BotTurn extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = ['actions' => 'array', 'skipped' => 'array'];

    public function character(): BelongsTo
    {
        return $this->belongsTo(Character::class);
    }
}
