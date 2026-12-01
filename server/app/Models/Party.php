<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A small group of players who share experience from each other's hunts. */
class Party extends Model
{
    protected $guarded = ['id'];

    public function leader(): BelongsTo
    {
        return $this->belongsTo(Character::class, 'leader_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(Character::class)->orderBy('party_joined_at')->orderBy('id');
    }

    public function invites(): HasMany
    {
        return $this->hasMany(PartyInvite::class);
    }
}
