<?php

namespace App\Http\Resources;

use App\Enums\Rarity;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Enemy */
class EnemyResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'level' => $this->level,
            'rarity' => $this->rarity,
            'rarity_name' => Rarity::from($this->rarity)->label(),
            'zone' => $this->zone,
            'hp' => $this->hp,
            'atk' => $this->atk,
            'def' => $this->def,
            'xp' => $this->xp(),
            'is_boss' => $this->is_boss,
        ];
    }
}
