<?php

namespace App\Http\Controllers\Api\V1;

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
            'tiers' => collect($this->crates->tiers())->map(fn ($t) => [
                'tier' => $t['tier'],
                'crate' => $t['crate'] ? new ItemResource($t['crate']) : null,
                'owned' => $t['crate'] ? $c->quantityOf($t['crate']->id) : 0,
                'odds' => (object) $t['odds'],
                'contents' => ItemResource::collection($t['contents']),
            ]),
            'keys' => $c->quantityOf(Item::idByKey('key_cache')),
            'pity' => $c->crate_pity,
            'pity_max' => config('game.pity_threshold'),
            'dust' => (int) $c->dust,
            'forge' => $this->crates->forgePool()->map(fn ($i) => ['item' => new ItemResource($i), 'cost' => config("game.forge_cost.{$i->rarity}")]),
            'recent_pulls' => $this->crates->recentBigPulls()->map(fn ($o) => ['player' => $o->character?->name(), 'item' => new ItemResource($o->item), 'at' => $o->created_at?->toIso8601String()]),
        ]);
    }

    /** Open a crate with a Cache Key. Returns the prize and a reel to animate. */
    public function open(Request $request, Item $item): JsonResponse
    {
        $r = $this->crates->open($this->character($request), $item);

        return $this->result($request, [
            'item' => new ItemResource($r['item']),
            'reel' => ItemResource::collection($r['reel']),
            'index' => $r['index'],
            'pity' => $r['pity'],
            'pity_max' => $r['pity_max'],
        ]);
    }

    /** Forge a Legendary or Mythic crate item from dust. */
    public function forge(Request $request, Item $item): JsonResponse
    {
        $this->crates->forge($this->character($request), $item);

        return $this->result($request, ['item' => new ItemResource($item)]);
    }
}
