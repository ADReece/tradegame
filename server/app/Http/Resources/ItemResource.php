<?php

namespace App\Http\Resources;

use App\Models\Item;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Item */
class ItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'key' => $this->key,
            'name' => $this->name,
            // Reforged suffix (null if none) and the name with it, e.g. "Iron Sword of the Bear".
            // atk/def/hp and effects below include its bonuses.
            'suffix' => $this->suffixInfo(),
            'display_name' => $this->displayName(),
            'reforgeable' => $this->isReforgeable(),
            // Workshop upgrade level; atk/def/hp and effects below include it.
            'plus' => $this->plus,
            // Pets only: level (1-20) and experience toward the next; stats and effects include the level.
            'pet_level' => $this->isPet() ? $this->petLevel : null,
            'pet_xp' => $this->isPet() ? $this->petXp : null,
            'pet_xp_next' => $this->isPet() ? config('game.pets.xp_per_level') * ($this->petLevel + 1) : null,
            'rarity' => $this->rarity,
            'rarity_name' => $this->rarityEnum()->label(),
            'slot' => $this->slot,
            'slot_name' => $this->slotEnum()->label(),
            // Pets: wearable once you're at least the pet's own level.
            'level_req' => $this->isPet() ? $this->petLevel : $this->level_req,
            'requirement' => $this->slotEnum()->requirement(),
            'atk' => $this->stat('atk'),
            'def' => $this->stat('def'),
            'hp' => $this->stat('hp'),
            // Upgraded copies: the stats at +0 (with any suffix), before the workshop bonus.
            'base' => $this->plus > 0 ? ['atk' => ($zero = $this->withPlus(0))->stat('atk'), 'def' => $zero->stat('def'), 'hp' => $zero->stat('hp')] : null,
            'use_action' => $this->useActionEnum()->name,
            'effects' => (object) array_merge($this->gearEffects(), $this->consumeEffects()),
            'effect_lines' => $this->effectLines(),
            // Elixirs only (null otherwise): the effects drinking one gives, and for how many minutes.
            'buff' => $this->buff(),
            'description' => $this->description,
            'crate_tier' => $this->crate_tier,
            'sell_value' => $this->sellValue(),
            // Dust from salvaging one (null if it can't be salvaged).
            'salvage_dust' => $this->slotEnum()->isSalvageable() ? (config('game.salvage_dust')[$this->rarity] ?? 1) : null,
            'source' => $this->source,
        ];
    }
}
