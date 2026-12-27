<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Someone else's character, as other players see it.
 *
 * @mixin \App\Models\Character
 */
class PlayerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name(),
            'level' => $this->level,
            'rating' => $this->rating,
            'is_bot' => (bool) $this->user?->is_bot,
            'shielded' => $this->isShielded(),
            'shield_until' => $this->shield_until?->toIso8601String(),
            // Away on an expedition: can't be attacked until they're back.
            'on_expedition' => $this->onExpedition(),
            'last_seen_at' => $this->last_seen_at?->toIso8601String(),
        ];
    }
}
