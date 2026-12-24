<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\ItemResource;
use App\Models\Item;
use App\Services\Game\ShopService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Shop & Merchant', description: 'Gold shop bundles, NPC silver merchant buying/selling, and Stripe Checkout for gold packages.', weight: 75)]
class ShopController extends Controller
{
    public function __construct(private readonly ShopService $shop) {}

    /**
     * Get shop and merchant catalogues.
     *
     * Returns gold shop items, silver merchant inventory, daily potion purchase limits, Stripe gold packages, and whether card payments are enabled.
     */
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

    /**
     * Buy items from the gold shop.
     *
     * Purchases `quantity` of the catalog item identified by `key` using gold.
     */
    public function buyGold(Request $request): JsonResponse
    {
        $data = $request->validate(['key' => ['required', Rule::in(array_keys(config('game.gold_prices')))], 'quantity' => ['required', 'integer']]);
        $r = $this->shop->buyWithGold($this->character($request), $data['key'], (int) $data['quantity']);

        return $this->result($request, ['bought' => ['item' => new ItemResource($r['item']), 'quantity' => $r['quantity'], 'gold_spent' => $r['gold_spent']]]);
    }

    /**
     * Buy items from the silver merchant.
     *
     * Purchases `quantity` of the merchant item identified by `key` using silver (subject to daily limits for potions).
     */
    public function buySilver(Request $request): JsonResponse
    {
        $data = $request->validate(['key' => ['required', 'string', 'max:40'], 'quantity' => ['required', 'integer', 'min:1', 'max:'.config('game.merchant_max_qty')]]);
        $r = $this->shop->buyWithSilver($this->character($request), $data['key'], (int) $data['quantity']);

        return $this->result($request, ['bought' => ['item' => new ItemResource($r['item']), 'quantity' => $r['quantity'], 'silver_spent' => $r['silver_spent']]]);
    }

    /**
     * Sell an item to the merchant.
     *
     * Sells one or more copies of an inventory item for silver (`sell_value`). Optional copy selectors (`plus`, `pet_level`, `pet_xp`, `suffix`) target a specific copy; otherwise the least valuable copy is sold.
     */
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

    /**
     * Sell multiple item copies to the merchant in a batch.
     *
     * Atomically sells all requested copies for silver; if any entry fails, nothing is sold.
     */
    public function sellManyToMerchant(Request $request): JsonResponse
    {
        $data = $request->validate(InventoryController::batchRules());
        $r = $this->shop->sellManyToMerchant($this->character($request), $data['items']);

        return $this->result($request, ['sold' => $r]);
    }

    /**
     * Start a Stripe Checkout session for a gold package.
     *
     * Creates a hosted Stripe Checkout session for the selected `package` key and returns its redirect `url`.
     */
    public function checkout(Request $request): JsonResponse
    {
        $data = $request->validate(['package' => ['required', Rule::in(array_keys(config('game.gold_packages')))]]);

        return response()->json(['url' => $this->shop->checkout($request->user(), $data['package'])]);
    }
}
