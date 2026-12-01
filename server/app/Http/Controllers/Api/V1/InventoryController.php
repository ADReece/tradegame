<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Slot;
use App\Game\BattleLog;
use App\Http\Resources\InventoryItemResource;
use App\Models\Character;
use App\Models\Item;
use App\Services\Game\CharacterService;
use App\Services\Game\InventoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class InventoryController extends Controller
{
    public function __construct(
        private readonly CharacterService $characters,
        private readonly InventoryService $inventory,
    ) {}

    /** Everything in your bags, gear first. */
    public function index(Request $request): JsonResponse
    {
        // Health potions always come first (strongest first) so they're quick to
        // find mid-hunt; then by slot, rarest and highest level first.
        $rows = $this->character($request)->inventory()->with('item')->get()
            ->sortBy(function ($r) {
                $heal = $r->item->slot === Slot::Consumable->value ? (int) ($r->item->effects['hp_pct'] ?? 0) : 0;

                return $heal > 0
                    ? sprintf('0-%03d-%s', 999 - $heal, $r->item->name)
                    : sprintf('1-%02d-%d-%05d-%s', $r->item->slot, 9 - $r->item->rarity, 99999 - $r->item->level_req, $r->item->name);
            })->values();

        return response()->json(['items' => InventoryItemResource::collection($rows)]);
    }

    /** Use an item: wear gear or drink a potion. */
    public function use(Request $request, Item $item): JsonResponse
    {
        $log = new BattleLog;
        $this->characters->locked($this->character($request), fn (Character $c) => $this->inventory->use($c, $item, $log));

        return $this->result($request, [], $log);
    }

    /** Take off whatever is in a gear slot. */
    public function unequip(Request $request): JsonResponse
    {
        $data = $request->validate(['slot' => ['required', Rule::in(array_map(fn ($s) => strtolower($s->name), Slot::wearable()))]]);
        $slot = constant(Slot::class.'::'.ucfirst($data['slot']));
        $this->characters->locked($this->character($request), fn (Character $c) => $this->inventory->unequip($c, $slot));

        return $this->result($request);
    }

    /** Break gear, pets or trinkets down into dust. */
    public function salvage(Request $request, Item $item): JsonResponse
    {
        $data = $request->validate(['quantity' => ['sometimes', 'integer', 'min:1', 'max:999']]);
        $dust = $this->characters->locked($this->character($request), fn (Character $c) => $this->inventory->salvage($c, $item, $data['quantity'] ?? 1));

        return $this->result($request, ['dust' => $dust]);
    }
}
