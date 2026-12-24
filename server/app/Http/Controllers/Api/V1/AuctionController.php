<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\AuctionResource;
use App\Http\Resources\ItemResource;
use App\Models\Auction;
use App\Models\Item;
use App\Services\Game\AuctionService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Auction House', description: 'Browse, create, bid on, buy out, and cancel player-to-player item auctions.', weight: 85)]
class AuctionController extends Controller
{
    public function __construct(private readonly AuctionService $auctions) {}

    /**
     * Search open auction listings.
     *
     * Paginated list of open auctions (one row per listing). Supports filtering by `q`, `slot`, `rarity`, `max_buyout`, `usable`, `sort`, and `per_page`.
     */
    public function index(Request $request): JsonResponse
    {
        $f = $this->filters($request, AuctionService::SORTS);
        $page = $this->auctions->search($f, (int) ($f['per_page'] ?? 24));

        return AuctionResource::collection($page)->additional(['sorts' => array_keys(AuctionService::SORTS)])->response();
    }

    /**
     * Search open auctions grouped by item.
     *
     * Returns one summary row per item showing listing count, total quantity available, lowest unit buyout, upgrade/pet level ranges, and earliest expiry.
     */
    public function items(Request $request): JsonResponse
    {
        $f = $this->filters($request, AuctionService::GROUP_SORTS);
        $page = $this->auctions->searchGroups($f, (int) ($f['per_page'] ?? 24));
        $items = Item::whereIn('id', collect($page->items())->pluck('item_id'))->get()->keyBy('id');

        return response()->json([
            'data' => collect($page->items())->map(fn ($g) => [
                'item' => new ItemResource($items[$g->item_id]),
                'listings' => (int) $g->listings,
                'quantity' => (int) $g->quantity,
                // Rounded up, so the cheapest one always costs at least this each.
                'lowest_unit_buyout' => (int) ceil((float) $g->lowest_unit),
                'lowest_buyout' => (int) $g->lowest_buyout,
                'plus' => ['min' => (int) $g->plus_min, 'max' => (int) $g->plus_max],
                'pet_level' => ['min' => (int) $g->pet_min, 'max' => (int) $g->pet_max],
                // How many of the listings carry a reforged suffix.
                'reforged' => (int) $g->reforged,
                'ends_first' => \Illuminate\Support\Carbon::parse($g->ends_first)->toIso8601String(),
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
            'sorts' => array_keys(AuctionService::GROUP_SORTS),
        ]);
    }

    /**
     * List all open auctions for a specific item.
     *
     * Returns the item metadata and every open sell listing for it, ordered cheapest per unit first.
     */
    public function itemListings(Item $item): JsonResponse
    {
        return response()->json([
            'item' => new ItemResource($item),
            'listings' => AuctionResource::collection($this->auctions->listingsFor($item)),
        ]);
    }

    private function filters(Request $request, array $sorts): array
    {
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:60'],
            'slot' => ['nullable', 'integer', 'between:1,8'],
            'rarity' => ['nullable', 'integer', 'between:0,6'],
            'max_buyout' => ['nullable', 'integer', 'min:1'],
            'usable' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(array_keys($sorts))],
            'per_page' => ['nullable', 'integer', 'between:1,60'],
        ]);
        if (! empty($f['usable'])) {
            $f['usable_level'] = $this->character($request)->level;
        }

        return $f;
    }

    /**
     * Get your own auctions and active bids.
     *
     * Returns your currently open listings, your 20 most recent closed listings, and open auctions where you are the current high bidder.
     */
    public function mine(Request $request): JsonResponse
    {
        $id = $this->character($request)->id;
        $with = ['item', 'seller.user', 'highBidder.user'];

        return response()->json([
            'open' => AuctionResource::collection(Auction::with($with)->where('seller_id', $id)->where('status', 'open')->orderBy('ends_at')->get()),
            'history' => AuctionResource::collection(Auction::with($with)->where('seller_id', $id)->where('status', '<>', 'open')->latest('closed_at')->limit(20)->get()),
            'bids' => AuctionResource::collection(Auction::with($with)->where('high_bidder_id', $id)->where('status', 'open')->orderBy('ends_at')->get()),
        ]);
    }

    /**
     * View a single auction listing.
     *
     * Returns full details for an auction including item stats, seller, current bid, buyout price, and expiry.
     */
    public function show(Auction $auction): AuctionResource
    {
        return new AuctionResource($auction->load('item', 'seller.user', 'highBidder.user'));
    }

    /**
     * Create a new auction listing.
     *
     * Places items from your bags into escrow and lists them for `hours` duration. Charges an upfront listing fee based on `buyout`.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'item_id' => ['required', 'integer', 'exists:items,id'],
            'plus' => ['sometimes', 'integer', 'min:0', 'max:'.config('game.workshop.max_plus')],
            'pet_level' => ['sometimes', 'integer', 'min:1', 'max:'.config('game.pets.max_level')],
            'pet_xp' => ['sometimes', 'integer', 'min:0'],
            'suffix' => ['sometimes', 'nullable', 'string', Rule::in(array_keys(config('game.reforge.suffixes')))],
            'quantity' => ['required', 'integer', 'min:1'],
            'starting_bid' => ['required', 'integer', 'min:1'],
            'buyout' => ['required', 'integer', 'min:2'],
            'hours' => ['required', 'integer', Rule::in(config('game.auction.durations'))],
        ]);
        $a = $this->auctions->post($this->character($request), Item::findOrFail($data['item_id']), $data['quantity'], $data['starting_bid'], $data['buyout'], $data['hours'], (int) ($data['plus'] ?? 0), (int) ($data['pet_level'] ?? 1), (int) ($data['pet_xp'] ?? 0), (string) ($data['suffix'] ?? ''));

        return $this->result($request, ['auction' => new AuctionResource($a->load('item', 'seller.user'))], status: 201);
    }

    /**
     * Place a bid on an auction.
     *
     * Places a silver bid of `amount` on an open auction. Pass `quantity` to guard against bidding on a stack that partially sold since you loaded it.
     */
    public function bid(Request $request, Auction $auction): JsonResponse
    {
        // quantity: the lot size the bidder saw, so a bid never lands on a lot that has since shrunk.
        $data = $request->validate(['amount' => ['required', 'integer', 'min:1'], 'quantity' => ['sometimes', 'nullable', 'integer', 'min:1']]);
        $a = $this->auctions->bid($this->character($request), $auction, $data['amount'], isset($data['quantity']) ? (int) $data['quantity'] : null);

        return $this->result($request, ['auction' => new AuctionResource($a->load('item', 'seller.user'))]);
    }

    /**
     * Buy out an auction immediately.
     *
     * Purchases the entire listing (or a partial `quantity` for stackable consumables) at the buyout price. Purchased items are delivered via a collectible notification parcel.
     */
    public function buyout(Request $request, Auction $auction): JsonResponse
    {
        $data = $request->validate(['quantity' => ['sometimes', 'nullable', 'integer', 'min:1']]);
        $a = $this->auctions->buyout($this->character($request), $auction, isset($data['quantity']) ? (int) $data['quantity'] : null);

        return $this->result($request, ['auction' => new AuctionResource($a->load('item', 'seller.user'))]);
    }

    /**
     * Cancel your own auction listing.
     *
     * Cancels an open auction you created (if permitted) and returns the escrowed items.
     */
    public function cancel(Request $request, Auction $auction): JsonResponse
    {
        $this->auctions->cancel($this->character($request), $auction);

        return $this->result($request);
    }
}
