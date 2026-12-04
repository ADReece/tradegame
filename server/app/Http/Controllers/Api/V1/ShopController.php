<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\ItemResource;
use App\Models\Item;
use App\Services\Game\ShopService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ShopController extends Controller
{
    public function __construct(private readonly ShopService $shop) {}

    /** Gold shop bundles, the silver merchant and real-money gold packages. */
    public function index(Request $request): JsonResponse
    {
        $me = $this->character($request);
        $c = $this->shop->catalogue($me);

        return response()->json([
            'gold' => collect($c['gold'])->map(fn ($r) => ['item' => new ItemResource($r['item'])] + array_diff_key($r, ['item' => 1])),
            'merchant' => collect($c['merchant'])->map(fn ($r) => ['item' => new ItemResource($r['item'])] + array_diff_key($r, ['item' => 1])),
            'merchant_daily' => $this->shop->dailyInfo($me),
            'packages' => $c['packages'],
            'payments_enabled' => $c['payments_enabled'],
            'merchant_max_quantity' => config('game.merchant_max_qty'),
        ]);
    }

    public function buyGold(Request $request): JsonResponse
    {
        $data = $request->validate(['key' => ['required', Rule::in(array_keys(config('game.gold_prices')))], 'quantity' => ['required', 'integer']]);
        $r = $this->shop->buyWithGold($this->character($request), $data['key'], (int) $data['quantity']);

        return $this->result($request, ['bought' => ['item' => new ItemResource($r['item']), 'quantity' => $r['quantity'], 'gold_spent' => $r['gold_spent']]]);
    }

    public function buySilver(Request $request): JsonResponse
    {
        $data = $request->validate(['key' => ['required', 'string', 'max:40'], 'quantity' => ['required', 'integer', 'min:1', 'max:'.config('game.merchant_max_qty')]]);
        $r = $this->shop->buyWithSilver($this->character($request), $data['key'], (int) $data['quantity']);

        return $this->result($request, ['bought' => ['item' => new ItemResource($r['item']), 'quantity' => $r['quantity'], 'silver_spent' => $r['silver_spent']]]);
    }

    /** Sell items to the merchant for silver (see each item's sell_value). */
    public function sellToMerchant(Request $request): JsonResponse
    {
        $data = $request->validate([
            'item_id' => ['required', 'integer', 'exists:items,id'], 'quantity' => ['sometimes', 'integer', 'min:1', 'max:999'],
            // Which copy: its + level, and for pets its level and experience (optional: the least valuable copy otherwise).
            'plus' => ['sometimes', 'integer', 'min:0', 'max:'.config('game.workshop.max_plus')],
            'pet_level' => ['sometimes', 'integer', 'min:1', 'max:'.config('game.pets.max_level')],
            'pet_xp' => ['sometimes', 'integer', 'min:0'],
            'suffix' => ['sometimes', 'nullable', 'string', Rule::in(array_keys(config('game.reforge.suffixes')))],
        ]);
        $opt = fn (string $k) => isset($data[$k]) ? (int) $data[$k] : null;
        $r = $this->shop->sellToMerchant($this->character($request), Item::findOrFail($data['item_id']), (int) ($data['quantity'] ?? 1), $opt('plus'), $opt('pet_level'), $opt('pet_xp'), array_key_exists('suffix', $data) ? (string) $data['suffix'] : null);

        return $this->result($request, ['sold' => ['item' => new ItemResource($r['item']), 'quantity' => $r['quantity'], 'silver_earned' => $r['silver_earned']]]);
    }

    /** Sell several copies to the merchant at once: all of them or none. */
    public function sellManyToMerchant(Request $request): JsonResponse
    {
        $data = $request->validate(InventoryController::batchRules());
        $r = $this->shop->sellManyToMerchant($this->character($request), $data['items']);

        return $this->result($request, ['sold' => $r]);
    }

    /** Start a Stripe Checkout for a gold package; returns the URL to open. */
    public function checkout(Request $request): JsonResponse
    {
        $data = $request->validate(['package' => ['required', Rule::in(array_keys(config('game.gold_packages')))]]);

        return response()->json(['url' => $this->shop->checkout($request->user(), $data['package'])]);
    }
}
