<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Auction */
class AuctionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $me = $request->user()?->character?->id;

        return [
            'id' => $this->id,
            'item' => new ItemResource($this->item->copyFrom($this)),
            'quantity' => $this->quantity,
            'seller' => $this->seller?->name(),
            'starting_bid' => (int) $this->starting_bid,
            'current_bid' => $this->current_bid === null ? null : (int) $this->current_bid,
            'minimum_bid' => $this->minimumBid(),
            'buyout' => (int) $this->buyout,
            // Per unit, so listings with different stack sizes compare fairly.
            'unit_buyout' => round($this->buyout / max(1, $this->quantity), 2),
            // Consumables can be bought a few at a time (POST buyout with a quantity).
            'splittable' => $this->isSplittable(),
            'has_bids' => $this->high_bidder_id !== null,
            'is_mine' => $me !== null && $this->seller_id === $me,
            'is_winning' => $me !== null && $this->high_bidder_id === $me,
            'status' => $this->status,
            'ends_at' => $this->ends_at->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
