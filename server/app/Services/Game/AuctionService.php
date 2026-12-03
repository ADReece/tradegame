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
            $this->inventory->give($me, $a->item_id, $a->quantity, plus: (int) $a->plus, petLevel: (int) $a->pet_level, petXp: (int) $a->pet_xp, suffix: (string) $a->suffix);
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
            $this->inventory->give(Character::lockForUpdate()->find($c->id), $a->item_id, $a->quantity, plus: (int) $a->plus, petLevel: (int) $a->pet_level, petXp: (int) $a->pet_xp, suffix: (string) $a->suffix);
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
                        $this->inventory->give($buyer, $a->item_id, $a->quantity, plus: (int) $a->plus, petLevel: (int) $a->pet_level, petXp: (int) $a->pet_xp, suffix: (string) $a->suffix);
                    }
                    $a->update(['status' => 'sold', 'closed_at' => now()]);
                } else {
                    $seller = Character::lockForUpdate()->find($a->seller_id);
                    if ($seller) {
                        $this->inventory->give($seller, $a->item_id, $a->quantity, plus: (int) $a->plus, petLevel: (int) $a->pet_level, petXp: (int) $a->pet_xp, suffix: (string) $a->suffix);
                    }
                    $a->update(['status' => 'expired', 'closed_at' => now()]);
                }
                $n++;
            });
        }

        return $n;
    }
}
