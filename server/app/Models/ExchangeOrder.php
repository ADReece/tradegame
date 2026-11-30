<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExchangeOrder extends Model
{
    protected $guarded = ['id'];

    public function character(): BelongsTo
    {
        return $this->belongsTo(Character::class);
    }
}
