<?php

namespace App\Http\Resources;

use App\Enums\Slot;
use App\Game\Balance;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The signed-in player's own character, with gear applied.
 *
 * @mixin \App\Models\Character
 */
class CharacterResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $gear = [];
        foreach (Slot::gearPositions() as $name => $position) {
            $item = $this->gear()[$position] ?? null;
            $gear[$name] = $item ? new ItemResource($item) : null;
        }
        $fx = $this->effects();

        return [
            'id' => $this->id,
            'name' => $this->name(),
            'level' => $this->level,
            'exp' => (int) $this->exp,
            'exp_to_next' => $this->xpForNextLevel(),
            'hp' => $this->hp,
            'max_hp' => $this->effectiveMaxHp(),
            'energy' => $this->energy,
            'max_energy' => $this->max_energy,
            'atk' => $this->effectiveAtk(),
            'def' => $this->effectiveDef(),
            'base' => ['atk' => $this->atk, 'def' => $this->def, 'max_hp' => $this->max_hp, 'max_energy' => $this->max_energy],
            'silver' => (int) $this->silver,
            'gold' => (int) $this->gold,
            'dust' => (int) $this->dust,
            'rating' => $this->rating,
            'crate_pity' => $this->crate_pity,
            'pity_max' => config('game.pity_threshold'),
            'pity_active' => Balance::maxRarityForLevel((int) $this->level) >= 5,
            'shield_until' => $this->shield_until?->toIso8601String(),
            // Away on an expedition until then (null when home): no hunting, raids, PvP or training, and safe from attack.
            'expedition_until' => $this->onExpedition() ? $this->expedition_until->toIso8601String() : null,
            // Elixirs at work, soonest to wear off first.
            'buffs' => $this->activeBuffs()->sortBy('ends_at')->values()->map(fn ($b) => [
                'item_id' => $b->item_id,
                'name' => $b->item?->name,
                'rarity' => $b->item?->rarity,
                'effect_lines' => array_map(fn ($k, $v) => sprintf(config("game.effects.$k"), $v), array_keys($b->effects), $b->effects),
                'ends_at' => $b->ends_at->toIso8601String(),
            ])->all(),
            'daily_available' => $this->dailyAvailable(),
            'gear' => $gear,
            'effects' => (object) $fx,
            'effect_lines' => array_values(array_filter(array_map(fn ($k, $v) => $v ? sprintf(config("game.effects.$k"), $v) : null, array_keys($fx), $fx))),
            'regen' => [
                'hp_per_minute' => (int) ceil($this->effectiveMaxHp() * (config('game.regen.hp_pct_per_minute') + ($fx['hp_regen_pct'] ?? 0)) / 100),
                'energy_per_minute' => config('game.regen.energy_per_minute') + ($fx['energy_regen'] ?? 0),
                'next_tick_at' => $this->regen_at?->copy()->addMinute()->toIso8601String(),
            ],
        ];
    }
}
