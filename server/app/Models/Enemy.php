<?php

namespace App\Models;

use App\Game\Balance;
use App\Game\Combatant;
use Illuminate\Database\Eloquent\Model;

class Enemy extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_boss' => 'boolean'];
    }

    public function combatant(?int $hp = null): Combatant
    {
        return new Combatant($this->name, $this->level, $this->atk, $this->def, $this->hp, $hp ?? $this->hp);
    }

    public function xp(): int
    {
        return Balance::enemyXp($this->level, $this->rarity, $this->bonus_xp);
    }
}
