<?php

namespace App\Http\Controllers\Api\V1;

use App\Game\Balance;
use App\Http\Resources\ItemResource;
use App\Models\Item;
use App\Services\Game\CrateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CrateController extends Controller
{
    public function __construct(private readonly CrateService $crates) {}

    /** Crate tiers with odds and contents, your crates and keys, recent big pulls and the forge. */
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
     * Open crates with Cache Keys (one key per crate). ?quantity= opens up to
     * 50 at once. Returns every prize, the best one, and a reel that lands on it.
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

    /** Forge a Legendary or Mythic crate item from dust. */
    public function forge(Request $request, Item $item): JsonResponse
    {
        $this->crates->forge($this->character($request), $item);

        return $this->result($request, ['item' => new ItemResource($item)]);
    }
}
