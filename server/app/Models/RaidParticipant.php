<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RaidParticipant extends Model
{
    public $incrementing = false;

    protected $primaryKey = null;

    protected $guarded = [];

    protected $casts = ['loot' => 'array'];

    public function character(): BelongsTo
    {
        return $this->belongsTo(Character::class);
    }
}
