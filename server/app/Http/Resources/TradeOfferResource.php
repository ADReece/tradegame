<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\TradeOffer */
class TradeOfferResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $me = $request->user()?->character?->id;
        $line = fn ($l) => ['item' => new ItemResource($l->item->withPlus((int) $l->plus)->withPet((int) $l->pet_level, (int) $l->pet_xp)), 'quantity' => $l->quantity];

        return [
            'id' => $this->id,
            'from' => $this->from?->name(),
            'to' => $this->to?->name(),
            'incoming' => $this->to_id === $me,
            'give' => ['items' => $this->give()->map($line), 'silver' => (int) $this->give_silver],
            'want' => ['items' => $this->want()->map($line), 'silver' => (int) $this->want_silver],
            'note' => $this->note,
            'status' => $this->isPending() ? 'pending' : ($this->status === 'pending' ? 'expired' : $this->status),
            'expires_at' => $this->expires_at->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'resolved_at' => $this->resolved_at?->toIso8601String(),
        ];
    }
}
