<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PetMission extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['ends_at' => 'datetime', 'returned_at' => 'datetime', 'rewards' => 'array', 'bound' => 'boolean'];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function character(): BelongsTo
    {
        return $this->belongsTo(Character::class);
    }

    /** The pet as it was sent. */
    public function pet(): Item
    {
        return $this->item->withPlus((int) $this->plus)->withPet((int) $this->pet_level, (int) $this->pet_xp);
    }

    public function isBack(): bool
    {
        return $this->ends_at->isPast();
    }
}
