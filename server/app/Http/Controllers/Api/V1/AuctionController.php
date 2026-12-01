<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\AuctionResource;
use App\Models\Auction;
use App\Models\Item;
use App\Services\Game\AuctionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AuctionController extends Controller
{
    public function __construct(private readonly AuctionService $auctions) {}

    /** Search open auctions. Filters: q, slot, rarity, max_buyout, usable (bool), sort, page. */
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:60'],
            'slot' => ['nullable', 'integer', 'between:1,8'],
            'rarity' => ['nullable', 'integer', 'between:0,6'],
            'max_buyout' => ['nullable', 'integer', 'min:1'],
            'usable' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(array_keys(AuctionService::SORTS))],
            'per_page' => ['nullable', 'integer', 'between:1,60'],
        ]);
        if (! empty($f['usable'])) {
            $f['usable_level'] = $this->character($request)->level;
        }
        $page = $this->auctions->search($f, (int) ($f['per_page'] ?? 24));

        return AuctionResource::collection($page)->additional(['sorts' => array_keys(AuctionService::SORTS)])->response();
    }

    /** Your open listings and recent results. */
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

    public function show(Auction $auction): AuctionResource
    {
        return new AuctionResource($auction->load('item', 'seller.user', 'highBidder.user'));
    }

    /** List an item. The auctioneer charges a fee of the buyout up front. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'item_id' => ['required', 'integer', 'exists:items,id'],
            'plus' => ['sometimes', 'integer', 'min:0', 'max:'.config('game.workshop.max_plus')],
            'pet_level' => ['sometimes', 'integer', 'min:1', 'max:'.config('game.pets.max_level')],
            'pet_xp' => ['sometimes', 'integer', 'min:0'],
            'quantity' => ['required', 'integer', 'min:1'],
            'starting_bid' => ['required', 'integer', 'min:1'],
            'buyout' => ['required', 'integer', 'min:2'],
            'hours' => ['required', 'integer', Rule::in(config('game.auction.durations'))],
        ]);
        $a = $this->auctions->post($this->character($request), Item::findOrFail($data['item_id']), $data['quantity'], $data['starting_bid'], $data['buyout'], $data['hours'], (int) ($data['plus'] ?? 0), (int) ($data['pet_level'] ?? 1), (int) ($data['pet_xp'] ?? 0));

        return $this->result($request, ['auction' => new AuctionResource($a->load('item', 'seller.user'))], status: 201);
    }

    public function bid(Request $request, Auction $auction): JsonResponse
    {
        $data = $request->validate(['amount' => ['required', 'integer', 'min:1']]);
        $a = $this->auctions->bid($this->character($request), $auction, $data['amount']);

        return $this->result($request, ['auction' => new AuctionResource($a->load('item', 'seller.user'))]);
    }

    public function buyout(Request $request, Auction $auction): JsonResponse
    {
        $a = $this->auctions->buyout($this->character($request), $auction);

        return $this->result($request, ['auction' => new AuctionResource($a->load('item', 'seller.user'))]);
    }

    public function cancel(Request $request, Auction $auction): JsonResponse
    {
        $this->auctions->cancel($this->character($request), $auction);

        return $this->result($request);
    }
}
