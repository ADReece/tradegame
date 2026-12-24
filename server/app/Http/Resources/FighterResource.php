<?php

namespace App\Http\Resources;

use App\Enums\Slot;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A character as a fighter: what the attack preview compares side by side.
 *
 * @mixin \App\Models\Character
 */
class FighterResource extends JsonResource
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
            'name' => $this->name(),
            'level' => $this->level,
            'rating' => $this->rating,
            'is_bot' => (bool) $this->user?->is_bot,
            'hp' => $this->hp,
            'max_hp' => $this->effectiveMaxHp(),
            'atk' => $this->effectiveAtk(),
            'def' => $this->effectiveDef(),
            'base' => ['atk' => $this->atk, 'def' => $this->def, 'max_hp' => $this->max_hp],
            'gear' => $gear,
            'effect_lines' => array_values(array_filter(array_map(fn ($k, $v) => $v ? sprintf(config("game.effects.$k"), $v) : null, array_keys($fx), $fx))),
            'shielded' => $this->isShielded(),
        ];
    }
}
