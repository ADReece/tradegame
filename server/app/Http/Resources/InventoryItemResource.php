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
            'bound' => (int) $this->bound_quantity,
            'tradeable' => $this->quantity - (int) $this->bound_quantity,
            'item' => new ItemResource($this->item),
        ];
    }
}
