<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Item */
class ItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'key' => $this->key,
            'name' => $this->name,
            'rarity' => $this->rarity,
            'rarity_name' => $this->rarityEnum()->label(),
            'slot' => $this->slot,
            'slot_name' => $this->slotEnum()->label(),
            'level_req' => $this->level_req,
            'requirement' => $this->slotEnum()->requirement(),
            'atk' => $this->atk,
            'def' => $this->def,
            'hp' => $this->hp,
            'use_action' => $this->useActionEnum()->name,
            'effects' => (object) array_merge($this->gearEffects(), $this->consumeEffects()),
            'effect_lines' => $this->effectLines(),
            'description' => $this->description,
            'crate_tier' => $this->crate_tier,
            'sell_value' => $this->sellValue(),
            'source' => $this->source,
        ];
    }
}
