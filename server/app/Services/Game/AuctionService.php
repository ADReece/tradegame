<?php

namespace App\Services\Game;

use App\Enums\Slot;
use App\Enums\UseAction;
use App\Game\GameException;
use App\Game\Mention;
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
        private readonly ParcelService $parcels,
    ) {}

    /**
     * How the grouped search (one row per item) can be ordered. Prices are per
     * unit, since listings of the same item come in different stack sizes.
     */
    public const GROUP_SORTS = [
        'price_asc' => ['lowest_unit', 'asc'],
        'price_desc' => ['lowest_unit', 'desc'],
        'available' => ['quantity', 'desc'],
        'ending' => ['ends_first', 'asc'],
        'newest' => ['newest', 'desc'],
        'rarity' => ['rarity', 'desc'],
        'name' => ['name', 'asc'],
    ];

    /** Open auctions matching filters: q, slot, rarity, max_buyout, usable_level, sort. */
    public function search(array $f, int $perPage = 24): LengthAwarePaginator
    {
        [$col, $dir] = self::SORTS[$f['sort'] ?? 'ending'] ?? self::SORTS['ending'];
        $q = $this->filtered($f)
            ->select('auctions.*', DB::raw('COALESCE(auctions.current_bid, auctions.starting_bid) AS bid_sort'))
            ->with(['item', 'seller.user', 'highBidder.user']);

        return $q->orderBy($col, $dir)->orderBy('auctions.id')->paginate($perPage)->withQueryString();
    }

    /**
     * One row per item with listings matching the filters: how many are on
     * sale, the cheapest buyout per unit, and the range of upgrade and pet
     * levels on offer. Rows carry item_id; the caller loads the items.
     */
    public function searchGroups(array $f, int $perPage = 24): LengthAwarePaginator
    {
        [$col, $dir] = self::GROUP_SORTS[$f['sort'] ?? 'price_asc'] ?? self::GROUP_SORTS['price_asc'];
        $q = $this->filtered($f)->toBase()
            ->groupBy('auctions.item_id')
            ->selectRaw('auctions.item_id, COUNT(*) AS listings, SUM(auctions.quantity) AS quantity')
            ->selectRaw('MIN(auctions.buyout / auctions.quantity) AS lowest_unit, MIN(auctions.buyout) AS lowest_buyout')
            ->selectRaw('MIN(auctions.plus) AS plus_min, MAX(auctions.plus) AS plus_max, MIN(auctions.pet_level) AS pet_min, MAX(auctions.pet_level) AS pet_max')
            ->selectRaw("SUM(CASE WHEN auctions.suffix <> '' THEN 1 ELSE 0 END) AS reforged")
            ->selectRaw('MIN(auctions.ends_at) AS ends_first, MAX(auctions.created_at) AS newest, MAX(items.rarity) AS rarity, MAX(items.name) AS name');

        return $q->orderBy($col, $dir)->orderBy('auctions.item_id')->paginate($perPage)->withQueryString();
    }

    /** Every open listing of one item, cheapest per unit first. */
    public function listingsFor(Item $item): \Illuminate\Support\Collection
    {
        return Auction::query()->open()->where('item_id', $item->id)
            ->with(['item', 'seller.user', 'highBidder.user'])
            ->orderByRaw('buyout / quantity')->orderBy('ends_at')->orderBy('id')
            ->get();
    }

    /** Open auctions joined to their items, narrowed by the search filters. */
    private function filtered(array $f): \Illuminate\Database\Eloquent\Builder
    {
        $q = Auction::query()->open()->join('items', 'items.id', '=', 'auctions.item_id');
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

        return $q;
    }

    public function post(Character $c, Item $item, int $qty, int $startingBid, int $buyout, int $hours, int $plus = 0, int $petLevel = 1, int $petXp = 0, string $suffix = ''): Auction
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

        return $this->characters->locked($c, function (Character $c) use ($item, $qty, $startingBid, $buyout, $hours, $fee, $plus, $petLevel, $petXp, $suffix) {
            if ($c->silver < $fee) {
                throw new GameException('You cannot afford the '.number_format($fee).' silver listing fee.');
            }
            $this->inventory->take($c, $item->id, $qty, tradeable: true, plus: $plus, petLevel: $petLevel, petXp: $petXp, suffix: $suffix);
            $c->silver -= $fee;
            $c->save();

            return Auction::create([
                'seller_id' => $c->id, 'item_id' => $item->id, 'plus' => $plus, 'pet_level' => $petLevel, 'pet_xp' => $petXp, 'suffix' => $suffix, 'quantity' => $qty,
                'starting_bid' => $startingBid, 'buyout' => $buyout, 'ends_at' => now()->addHours($hours),
            ]);
        });
    }

    public function bid(Character $c, Auction $auction, int $amount, ?int $expectQty = null): Auction
    {
        return DB::transaction(function () use ($c, $auction, $amount, $expectQty) {
            $a = Auction::lockForUpdate()->findOrFail($auction->id);
            if (! $a->isOpen()) {
                throw new GameException('That auction has ended.');
            }
            if ($expectQty !== null && $expectQty !== (int) $a->quantity) {
                throw new GameException("Some of that lot has been bought; there are {$a->quantity} left now. Check the price and bid again.");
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

    /**
     * Buys a listing outright, or just $qty of a consumable stack (null = all
     * of it) at the same price each, rounded up. The buyer collects the items
     * and the seller the silver from their notifications. Returns the sale.
     */
    public function buyout(Character $c, Auction $auction, ?int $qty = null): Auction
    {
        return DB::transaction(function () use ($c, $auction, $qty) {
            $a = Auction::with('item')->lockForUpdate()->findOrFail($auction->id);
            if (! $a->isOpen()) {
                throw new GameException('That auction has ended.');
            }
            if ($a->seller_id === $c->id) {
                throw new GameException('You cannot buy your own listing.');
            }
            $qty ??= (int) $a->quantity;
            if ($qty < 1 || $qty > $a->quantity) {
                throw new GameException('There '.($a->quantity === 1 ? 'is only 1' : "are only {$a->quantity}").' for sale.');
            }
            $partial = $qty < $a->quantity;
            if ($partial && ! $a->isSplittable()) {
                throw new GameException('Only consumables can be bought a few at a time. Buy the whole lot.');
            }
            $cost = $partial ? (int) ceil($a->buyout * $qty / $a->quantity) : (int) $a->buyout;
            $ids = array_unique(array_filter([$c->id, $a->seller_id, $a->high_bidder_id]));
            $chars = Character::with('user')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $me = $chars[$c->id];
            if ($me->silver < $cost) {
                throw new GameException('You do not have enough silver.');
            }

            if ($partial) {
                $sale = $this->split($a, $me, $qty, $cost, $chars);
            } else {
                if ($a->high_bidder_id) {
                    $chars[$a->high_bidder_id]->increment('silver', $a->current_bid);
                }
                $a->update(['status' => 'sold', 'high_bidder_id' => $me->id, 'current_bid' => $a->buyout, 'closed_at' => now()]);
                $sale = $a;
            }
            $me->decrement('silver', $cost);
            $this->deliverSale($sale, $me, $chars[$a->seller_id] ?? null, $cost);

            return $sale;
        });
    }

    /**
     * Takes $qty off an open consumable listing as its own sold row. What's
     * left keeps the same prices each, and a standing bid shrinks to match
     * (the difference goes back to the bidder).
     *
     * @param  \Illuminate\Support\Collection<int, Character>  $chars  the locked buyer, seller and high bidder
     */
    private function split(Auction $a, Character $buyer, int $qty, int $cost, \Illuminate\Support\Collection $chars): Auction
    {
        $q = (int) $a->quantity;
        $left = $q - $qty;
        $restBuyout = (int) $a->buyout - $cost;
        if ($restBuyout < 2) {
            throw new GameException('That would leave too little to sell. Buy the whole lot.');
        }
        $restStart = min(max(1, intdiv($a->starting_bid * $left, $q)), $restBuyout - 1);
        $rest = ['quantity' => $left, 'buyout' => $restBuyout, 'starting_bid' => $restStart];
        if ($a->high_bidder_id) {
            $restBid = min(max($restStart, intdiv($a->current_bid * $left, $q)), $restBuyout - 1);
            $refund = (int) $a->current_bid - $restBid;
            $rest['current_bid'] = $restBid;
            $bidder = $chars[$a->high_bidder_id];
            if ($refund > 0) {
                $bidder->increment('silver', $refund);
            }
            if ($bidder->user) {
                $what = Mention::item($a->item->copyFrom($a));
                $this->parcels->send($bidder, "Some of the {$what} you bid on were bought outright. Your bid now covers the {$left} left at ".number_format($restBid).' silver'.($refund > 0 ? '; '.number_format($refund).' silver came back to you' : '').'.', [$what]);
            }
        }

        $sale = $a->replicate();
        $sale->fill([
            'quantity' => $qty, 'starting_bid' => max(1, $cost - 1), 'buyout' => $cost, 'current_bid' => $cost,
            'high_bidder_id' => $buyer->id, 'status' => 'sold', 'closed_at' => now(),
        ]);
        $sale->save();
        $a->update($rest);

        return $sale;
    }

    /** Sends a sale's items to the buyer and its silver to the seller, each in a notification to collect. */
    private function deliverSale(Auction $sale, ?Character $buyer, ?Character $seller, int $price): void
    {
        $what = Mention::item($sale->item->copyFrom($sale));
        $lot = $sale->quantity > 1 ? " ×{$sale->quantity}" : '';
        $silver = number_format($price);
        if ($buyer?->user) {
            $this->parcels->send($buyer, "🛒 You bought {$what}{$lot} for {$silver} silver. Collect it here.", [$what], item: $this->copyOf($sale));
        }
        if ($seller?->user) {
            $who = $buyer ? Mention::player($buyer) : null;
            $this->parcels->send($seller, "💰 Your {$what}{$lot} sold".($who ? " to {$who}" : '')." for {$silver} silver. Collect it here.", array_filter([$what, $who]), silver: $price);
        }
    }

    /** @return array<string, int|string> the item copy a listing holds, as parcel attributes */
    private function copyOf(Auction $a): array
    {
        return ['item_id' => $a->item_id, 'quantity' => (int) $a->quantity, 'plus' => (int) $a->plus, 'pet_level' => (int) $a->pet_level, 'pet_xp' => (int) $a->pet_xp, 'suffix' => (string) $a->suffix];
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
            $this->inventory->give(Character::lockForUpdate()->find($c->id), $a->item_id, $a->quantity, plus: (int) $a->plus, petLevel: (int) $a->pet_level, petXp: (int) $a->pet_xp, suffix: (string) $a->suffix);
        });
    }

    /**
     * Closes auctions past their end time: the winner collects the items and the
     * seller the silver (or, unsold, the items back) from their notifications.
     * Returns how many were settled.
     */
    public function settle(): int
    {
        $n = 0;
        foreach (Auction::where('status', 'open')->where('ends_at', '<=', now())->pluck('id') as $id) {
            DB::transaction(function () use ($id, &$n) {
                $a = Auction::with('item')->lockForUpdate()->find($id);
                if (! $a || $a->status !== 'open') {
                    return;
                }
                $what = Mention::item($a->item->copyFrom($a));
                $lot = $a->quantity > 1 ? " ×{$a->quantity}" : '';
                if ($a->high_bidder_id) {
                    $chars = Character::with('user')->whereIn('id', [$a->seller_id, $a->high_bidder_id])->get()->keyBy('id');
                    $buyer = $chars[$a->high_bidder_id] ?? null;
                    $seller = $chars[$a->seller_id] ?? null;
                    $price = number_format($a->current_bid);
                    if ($buyer?->user) {
                        $this->parcels->send($buyer, "🔨 You won the auction for {$what}{$lot} with your bid of {$price} silver. Collect it here.", [$what], item: $this->copyOf($a));
                    }
                    if ($seller?->user) {
                        $who = $buyer ? Mention::player($buyer) : null;
                        $this->parcels->send($seller, "💰 Your {$what}{$lot} sold".($who ? " to {$who}" : '')." for {$price} silver. Collect it here.", array_filter([$what, $who]), silver: (int) $a->current_bid);
                    }
                    $a->update(['status' => 'sold', 'closed_at' => now()]);
                } else {
                    $seller = Character::with('user')->find($a->seller_id);
                    if ($seller?->user) {
                        $this->parcels->send($seller, "⌛ Nobody bought your {$what}{$lot}. Collect it here.", [$what], item: $this->copyOf($a));
                    }
                    $a->update(['status' => 'expired', 'closed_at' => now()]);
                }
                $n++;
            });
        }

        return $n;
    }
}
