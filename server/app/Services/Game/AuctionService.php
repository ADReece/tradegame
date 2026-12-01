<?php

namespace App\Services\Game;

use App\Enums\Slot;
use App\Enums\UseAction;
use App\Game\GameException;
use App\Models\Auction;
use App\Models\Character;
use App\Models\Item;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class AuctionService
{
    public const SORTS = [
        'ending' => ['ends_at', 'asc'],
        'newest' => ['created_at', 'desc'],
        'price_asc' => ['buyout', 'asc'],
        'price_desc' => ['buyout', 'desc'],
        'bid_asc' => ['bid_sort', 'asc'],
        'rarity' => ['items.rarity', 'desc'],
    ];

    public function __construct(
        private readonly CharacterService $characters,
        private readonly InventoryService $inventory,
    ) {}

    /** Open auctions matching filters: q, slot, rarity, max_buyout, usable_level, sort. */
    public function search(array $f, int $perPage = 24): LengthAwarePaginator
    {
        [$col, $dir] = self::SORTS[$f['sort'] ?? 'ending'] ?? self::SORTS['ending'];
        $q = Auction::query()->open()
            ->select('auctions.*', DB::raw('COALESCE(auctions.current_bid, auctions.starting_bid) AS bid_sort'))
            ->join('items', 'items.id', '=', 'auctions.item_id')
            ->with(['item', 'seller.user', 'highBidder.user']);
        if (($term = trim((string) ($f['q'] ?? ''))) !== '') {
            $q->where('items.name', 'like', '%'.addcslashes($term, '%_\\').'%');
        }
        if (! empty($f['slot'])) {
            $q->where('items.slot', (int) $f['slot']);
        }
        if (isset($f['rarity']) && $f['rarity'] !== '') {
            $q->where('items.rarity', (int) $f['rarity']);
        }
        if (! empty($f['max_buyout'])) {
            $q->where('auctions.buyout', '<=', (int) $f['max_buyout']);
        }
        if (! empty($f['usable_level'])) {
            $q->where(fn ($w) => $w->where('items.use_action', '<>', UseAction::Wear->value)->orWhere('items.level_req', '<=', (int) $f['usable_level']));
        }

        return $q->orderBy($col, $dir)->orderBy('auctions.id')->paginate($perPage)->withQueryString();
    }

    public function post(Character $c, Item $item, int $qty, int $startingBid, int $buyout, int $hours, int $plus = 0, int $petLevel = 1, int $petXp = 0): Auction
    {
        if ($item->slotEnum() === Slot::Key) {
            throw new GameException('That item cannot be listed.');
        }
        if ($qty < 1 || $startingBid < 1 || $buyout <= $startingBid) {
            throw new GameException('The starting bid must be below the buyout, and both above zero.');
        }
        if (! in_array($hours, config('game.auction.durations'), true)) {
            throw new GameException('Choose a valid duration.');
        }
        $fee = (int) ceil($buyout * config('game.auction.fee_pct'));

        return $this->characters->locked($c, function (Character $c) use ($item, $qty, $startingBid, $buyout, $hours, $fee, $plus, $petLevel, $petXp) {
            if ($c->silver < $fee) {
                throw new GameException('You cannot afford the '.number_format($fee).' silver listing fee.');
            }
            $this->inventory->take($c, $item->id, $qty, tradeable: true, plus: $plus, petLevel: $petLevel, petXp: $petXp);
            $c->silver -= $fee;
            $c->save();

            return Auction::create([
                'seller_id' => $c->id, 'item_id' => $item->id, 'plus' => $plus, 'pet_level' => $petLevel, 'pet_xp' => $petXp, 'quantity' => $qty,
                'starting_bid' => $startingBid, 'buyout' => $buyout, 'ends_at' => now()->addHours($hours),
            ]);
        });
    }

    public function bid(Character $c, Auction $auction, int $amount): Auction
    {
        return DB::transaction(function () use ($c, $auction, $amount) {
            $a = Auction::lockForUpdate()->findOrFail($auction->id);
            if (! $a->isOpen()) {
                throw new GameException('That auction has ended.');
            }
            if ($a->seller_id === $c->id) {
                throw new GameException('You cannot bid on your own listing.');
            }
            if ($amount < $a->minimumBid()) {
                throw new GameException('Bid at least '.number_format($a->minimumBid()).' silver.');
            }
            if ($amount >= $a->buyout) {
                throw new GameException('That is the buyout price. Use Buy now instead.');
            }
            $ids = array_filter([$c->id, $a->high_bidder_id]);
            $chars = Character::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $me = $chars[$c->id];
            if ($me->silver < $amount) {
                throw new GameException('You do not have enough silver.');
            }
            if ($a->high_bidder_id) {
                $prev = $chars[$a->high_bidder_id];
                $prev->silver += $a->current_bid;
                $prev->save();
                $me->refresh();
            }
            $me->silver -= $amount;
            $me->save();
            $a->update(['current_bid' => $amount, 'high_bidder_id' => $me->id]);

            return $a;
        });
    }

    public function buyout(Character $c, Auction $auction): Auction
    {
        return DB::transaction(function () use ($c, $auction) {
            $a = Auction::lockForUpdate()->findOrFail($auction->id);
            if (! $a->isOpen()) {
                throw new GameException('That auction has ended.');
            }
            if ($a->seller_id === $c->id) {
                throw new GameException('You cannot buy your own listing.');
            }
            $ids = array_unique(array_filter([$c->id, $a->seller_id, $a->high_bidder_id]));
            $chars = Character::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $me = $chars[$c->id];
            if ($me->silver < $a->buyout) {
                throw new GameException('You do not have enough silver.');
            }
            if ($a->high_bidder_id) {
                $chars[$a->high_bidder_id]->increment('silver', $a->current_bid);
                $me->refresh();
            }
            $me->decrement('silver', $a->buyout);
            $chars[$a->seller_id]->increment('silver', $a->buyout);
            $this->inventory->give($me, $a->item_id, $a->quantity, plus: (int) $a->plus, petLevel: (int) $a->pet_level, petXp: (int) $a->pet_xp);
            $a->update(['status' => 'sold', 'high_bidder_id' => $me->id, 'current_bid' => $a->buyout, 'closed_at' => now()]);

            return $a;
        });
    }

    public function cancel(Character $c, Auction $auction): void
    {
        DB::transaction(function () use ($c, $auction) {
            $a = Auction::lockForUpdate()->findOrFail($auction->id);
            if ($a->seller_id !== $c->id) {
                throw new GameException('That is not your listing.');
            }
            if ($a->status !== 'open') {
                throw new GameException('That listing is already closed.');
            }
            if ($a->high_bidder_id) {
                throw new GameException('You cannot cancel a listing that has bids.');
            }
            $a->update(['status' => 'cancelled', 'closed_at' => now()]);
            $this->inventory->give(Character::lockForUpdate()->find($c->id), $a->item_id, $a->quantity, plus: (int) $a->plus, petLevel: (int) $a->pet_level, petXp: (int) $a->pet_xp);
        });
    }

    /** Closes auctions past their end time. Returns how many were settled. */
    public function settle(): int
    {
        $n = 0;
        foreach (Auction::where('status', 'open')->where('ends_at', '<=', now())->pluck('id') as $id) {
            DB::transaction(function () use ($id, &$n) {
                $a = Auction::lockForUpdate()->find($id);
                if (! $a || $a->status !== 'open') {
                    return;
                }
                if ($a->high_bidder_id) {
                    $buyer = Character::lockForUpdate()->find($a->high_bidder_id);
                    Character::whereKey($a->seller_id)->increment('silver', $a->current_bid);
                    if ($buyer) {
                        $this->inventory->give($buyer, $a->item_id, $a->quantity, plus: (int) $a->plus, petLevel: (int) $a->pet_level, petXp: (int) $a->pet_xp);
                    }
                    $a->update(['status' => 'sold', 'closed_at' => now()]);
                } else {
                    $seller = Character::lockForUpdate()->find($a->seller_id);
                    if ($seller) {
                        $this->inventory->give($seller, $a->item_id, $a->quantity, plus: (int) $a->plus, petLevel: (int) $a->pet_level, petXp: (int) $a->pet_xp);
                    }
                    $a->update(['status' => 'expired', 'closed_at' => now()]);
                }
                $n++;
            });
        }

        return $n;
    }
}
