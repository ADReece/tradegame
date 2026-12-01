<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\InventoryItem */
class InventoryItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'quantity' => $this->quantity,
            'plus' => (int) $this->plus,
            'bound' => (int) $this->bound_quantity,
            'tradeable' => $this->quantity - (int) $this->bound_quantity,
            'item' => new ItemResource($this->item->withPlus((int) $this->plus)),
        ];
    }
}
