<?php

namespace App\Http\Controllers\Api\V1;

use App\Game\Balance;
use App\Http\Resources\ItemResource;
use App\Models\Item;
use App\Services\Game\CrateService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Crates & Forge', description: 'Crate drop tables, pity counter, opening crates with Cache Keys, and forging Legendary/Mythic items from dust.', weight: 80)]
class CrateController extends Controller
{
    public function __construct(private readonly CrateService $crates) {}

    /**
     * Get crate tiers, drop odds, pity progress, and forge pool.
     *
     * Returns all crate tiers with odds and loot tables, your owned crates/keys/dust, pity progress, recent high-rarity pulls, and dust-forgeable items.
     */
    public function index(Request $request): JsonResponse
    {
        $c = $this->character($request);

        return response()->json([
            'tiers' => collect($this->crates->tiers((int) $c->level))->map(fn ($t) => [
                'tier' => $t['tier'],
                'crate' => $t['crate'] ? new ItemResource($t['crate']) : null,
                'owned' => $t['crate'] ? $c->quantityOf($t['crate']->id) : 0,
                'odds' => (object) $t['odds'],
                'contents' => ItemResource::collection($t['contents']),
            ]),
            'keys' => $c->quantityOf(Item::idByKey('key_cache')),
            'pity' => $c->crate_pity,
            'pity_max' => config('game.pity_threshold'),
            'pity_active' => Balance::maxRarityForLevel((int) $c->level) >= 5,
            'dust' => (int) $c->dust,
            'forge' => $this->crates->forgePool()->map(fn ($i) => ['item' => new ItemResource($i), 'cost' => config("game.forge_cost.{$i->rarity}")]),
            'recent_pulls' => $this->crates->recentBigPulls()->map(fn ($p) => ['item' => new ItemResource($p['item'])] + $p),
        ]);
    }

    /**
     * Open one or more crates.
     *
     * Consumes crates and Cache Keys (one key per crate, up to 50 at once via `quantity`). Returns every won item, the rarest highlight `item`, and a spin `reel` landing on `index`.
     */
    public function open(Request $request, Item $item): JsonResponse
    {
        $data = $request->validate(['quantity' => ['sometimes', 'integer', 'min:1', 'max:'.CrateService::MAX_OPEN]]);
        $r = $this->crates->open($this->character($request), $item, (int) ($data['quantity'] ?? 1));

        return $this->result($request, [
            'item' => new ItemResource($r['item']),
            'items' => ItemResource::collection($r['items']),
            'reel' => ItemResource::collection($r['reel']),
            'index' => $r['index'],
            'pity' => $r['pity'],
            'pity_max' => $r['pity_max'],
            'crates_left' => $r['crates_left'],
            'keys_left' => $r['keys_left'],
        ]);
    }

    /**
     * Forge a crate item from dust.
     *
     * Spends crafting dust to directly forge a Legendary or Mythic item from the forge pool.
     */
    public function forge(Request $request, Item $item): JsonResponse
    {
        $this->crates->forge($this->character($request), $item);

        return $this->result($request, ['item' => new ItemResource($item)]);
    }
}
