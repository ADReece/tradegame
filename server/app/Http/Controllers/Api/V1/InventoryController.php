<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Slot;
use App\Game\BattleLog;
use App\Game\GameException;
use App\Http\Resources\InventoryItemResource;
use App\Models\Character;
use App\Models\Item;
use App\Services\Game\CharacterService;
use App\Services\Game\InventoryService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Inventory & Gear', description: 'Bag contents, equipping gear, drinking consumables, unequipping, and salvaging items into dust.', weight: 35)]
class InventoryController extends Controller
{
    public function __construct(
        private readonly CharacterService $characters,
        private readonly InventoryService $inventory,
    ) {}

    /**
     * List inventory items.
     *
     * Returns everything in your bags sorted with health potions first, then energy potions, then gear and other items by slot, rarity, and level.
     */
    public function index(Request $request): JsonResponse
    {
        // Health potions always come first, then energy potions (each strongest
        // first), so they're quick to find mid-hunt; then by slot, rarest and
        // highest level first.
        $rows = $this->character($request)->inventory()->with('item')->get()
            ->sortBy(function ($r) {
                $potion = $r->item->slot === Slot::Consumable->value ? $r->item->effects ?? [] : [];
                $heal = (int) ($potion['hp_pct'] ?? 0);
                $energy = (int) ($potion['energy'] ?? 0);

                return $heal > 0 ? sprintf('0-0-%03d-%s', 999 - $heal, $r->item->name)
                    : ($energy > 0 ? sprintf('0-1-%03d-%s', 999 - $energy, $r->item->name)
                    : sprintf('1-%02d-%d-%05d-%s-%02d-%02d-%06d', $r->item->slot, 9 - $r->item->rarity, 99999 - $r->item->level_req, $r->item->name, 99 - $r->plus, 99 - $r->pet_level, 999999 - $r->pet_xp).'-'.$r->suffix);
            })->values();

        return response()->json(['items' => InventoryItemResource::collection($rows)]);
    }

    /**
     * Use or equip an inventory item.
     *
     * Equips wearable gear or consumes a potion. Optionally pass `plus`, `suffix`, `pet_level`, `pet_xp` to target a specific copy, and `slot` (`trinket` or `trinket2`) for trinkets.
     */
    public function use(Request $request, Item $item): JsonResponse
    {
        // plus, suffix (and for pets pet_level/pet_xp): which copy (default: the best one). slot: trinket or trinket2, for trinkets.
        $data = $request->validate($this->copyRules() + ['slot' => ['sometimes', Rule::in(['trinket', 'trinket2'])]]);
        $log = new BattleLog;
        $this->characters->locked($this->character($request), fn (Character $c) => $this->inventory->use($c, $item, $log, isset($data['plus']) ? (int) $data['plus'] : null, $data['slot'] ?? null,
            isset($data['pet_level']) ? (int) $data['pet_level'] : null, isset($data['pet_level']) ? (int) ($data['pet_xp'] ?? 0) : null, $this->suffix($data)));

        return $this->result($request, [], $log);
    }

    /**
     * Unequip a gear slot.
     *
     * Moves the currently equipped item in the specified slot back into your bags.
     */
    public function unequip(Request $request): JsonResponse
    {
        $data = $request->validate(['slot' => ['required', Rule::in(array_keys(Slot::gearPositions()))]]);
        $position = Slot::gearPositions()[$data['slot']];
        $this->characters->locked($this->character($request), fn (Character $c) => $this->inventory->unequip($c, $position));

        return $this->result($request);
    }

    /**
     * Salvage an item into dust.
     *
     * Breaks down one or more copies of salvageable gear, pets, or trinkets into crafting dust.
     */
    public function salvage(Request $request, Item $item): JsonResponse
    {
        $data = $request->validate(['quantity' => ['sometimes', 'integer', 'min:1', 'max:999']] + $this->copyRules());
        $dust = $this->characters->locked($this->character($request), fn (Character $c) => $this->inventory->salvage($c, $item, $data['quantity'] ?? 1, (int) ($data['plus'] ?? 0), (int) ($data['pet_level'] ?? 1), (int) ($data['pet_xp'] ?? 0), $this->suffix($data) ?? ''));

        return $this->result($request, ['dust' => $dust]);
    }

    /**
     * Salvage multiple item copies in a batch.
     *
     * Atomically salvages all requested item copies into dust; if any entry fails validation or game rules, none are salvaged.
     */
    public function salvageMany(Request $request): JsonResponse
    {
        $data = $request->validate($this->batchRules());
        $dust = $this->characters->locked($this->character($request), function (Character $c) use ($data) {
            $items = Item::findMany(array_column($data['items'], 'item_id'))->keyBy('id');

            return collect($data['items'])->sum(function (array $r) use ($c, $items) {
                $item = $items[$r['item_id']];
                try {
                    return $this->inventory->salvage($c, $item, (int) ($r['quantity'] ?? 1), (int) ($r['plus'] ?? 0), (int) ($r['pet_level'] ?? 1), (int) ($r['pet_xp'] ?? 0), (string) ($r['suffix'] ?? ''));
                } catch (GameException $e) {
                    throw new GameException("{$item->name}: {$e->getMessage()}");
                }
            });
        });

        return $this->result($request, ['dust' => $dust, 'salvaged' => (int) collect($data['items'])->sum(fn ($r) => $r['quantity'] ?? 1)]);
    }

    /** A list of copies for a batch action: item_id, quantity and which copy. */
    public static function batchRules(int $max = 500): array
    {
        $rules = ['items' => ['required', 'array', 'min:1', 'max:'.$max], 'items.*.item_id' => ['required', 'integer', 'exists:items,id'], 'items.*.quantity' => ['sometimes', 'integer', 'min:1', 'max:999']];
        foreach (self::copyRules() as $k => $r) {
            $rules["items.*.$k"] = $r;
        }

        return $rules;
    }

    /** The suffix asked for: null when not sent (any copy), '' for a plain copy. */
    private function suffix(array $data): ?string
    {
        return array_key_exists('suffix', $data) ? (string) $data['suffix'] : null;
    }

    /** Which copy of an item: its + level and reforged suffix, and for pets its pet level and experience. */
    private static function copyRules(): array
    {
        return [
            'suffix' => ['sometimes', 'nullable', 'string', Rule::in(array_keys(config('game.reforge.suffixes')))],
            'plus' => ['sometimes', 'integer', 'min:0', 'max:'.config('game.workshop.max_plus')],
            'pet_level' => ['sometimes', 'integer', 'min:1', 'max:'.config('game.pets.max_level')],
            'pet_xp' => ['sometimes', 'integer', 'min:0'],
        ];
    }
}
