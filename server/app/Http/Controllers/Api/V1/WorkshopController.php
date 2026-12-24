<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Slot;
use App\Http\Resources\ItemResource;
use App\Services\Game\WorkshopService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The workshop: upgrade gear from +1 to +15 with gold, or reforge it for a random suffix. */
#[Group('Workshop', description: 'Upgrade gear from +1 to +15 with gold or reforge weapons, shields, and armour for random suffixes.', weight: 40)]
class WorkshopController extends Controller
{
    public function __construct(private readonly WorkshopService $workshop) {}

    /**
     * View workshop gear and upgrade odds.
     *
     * Returns all upgradeable and reforgeable items (worn and in bags) with their next upgrade cost, success odds, and projected stats.
     */
    public function index(Request $request): JsonResponse
    {
        return response()->json($this->present($this->workshop->view($this->character($request))));
    }

    /**
     * Attempt a gear upgrade.
     *
     * Spends gold to upgrade worn gear (pass `slot`, e.g. `weapon` or `trinket2`) or a bag copy (pass `item_id` and copy selectors `plus`, `pet_level`, `pet_xp`, `suffix`).
     */
    public function upgrade(Request $request): JsonResponse
    {
        $data = $request->validate([
            'slot' => ['required_without:item_id', 'nullable', Rule::in(array_keys(Slot::gearPositions()))],
            'item_id' => ['required_without:slot', 'nullable', 'integer'],
            'plus' => ['sometimes', 'integer', 'min:0', 'max:'.config('game.workshop.max_plus')],
            'pet_level' => ['sometimes', 'integer', 'min:1', 'max:'.config('game.pets.max_level')],
            'pet_xp' => ['sometimes', 'integer', 'min:0'],
            'suffix' => $this->suffixRule(),
        ]);
        $r = $this->workshop->upgrade($this->character($request), $data['slot'] ?? null, isset($data['item_id']) ? (int) $data['item_id'] : null, (int) ($data['plus'] ?? 0), (int) ($data['pet_level'] ?? 1), (int) ($data['pet_xp'] ?? 0), (string) ($data['suffix'] ?? ''));

        return $this->result($request, [
            'upgrade' => ['outcome' => $r['outcome'], 'from' => $r['from'], 'to' => $r['to'], 'gold' => $r['gold'], 'gold_spent' => $r['gold_spent'], 'item' => new ItemResource($r['item'])],
            'workshop' => $this->present($this->workshop->view($this->character($request))),
        ]);
    }

    /**
     * Reforge an item for a random suffix.
     *
     * Pays silver and dust to roll a new random suffix on worn gear (`slot`: `weapon`, `shield`, or `armour`) or a bag copy (`item_id`, `plus`, and current `suffix`).
     */
    public function reforge(Request $request): JsonResponse
    {
        $data = $request->validate([
            'slot' => ['required_without:item_id', 'nullable', Rule::in(['weapon', 'shield', 'armour'])],
            'item_id' => ['required_without:slot', 'nullable', 'integer'],
            'plus' => ['sometimes', 'integer', 'min:0', 'max:'.config('game.workshop.max_plus')],
            'suffix' => $this->suffixRule(),
        ]);
        $r = $this->workshop->reforge($this->character($request), $data['slot'] ?? null, isset($data['item_id']) ? (int) $data['item_id'] : null, (int) ($data['plus'] ?? 0), (string) ($data['suffix'] ?? ''));

        return $this->result($request, [
            'reforge' => ['from' => $r['from'] ?: null, 'to' => $r['to'], 'gold' => $r['gold'], 'item' => new ItemResource($r['item'])],
            'workshop' => $this->present($this->workshop->view($this->character($request))),
        ]);
    }

    private function suffixRule(): array
    {
        return ['sometimes', 'nullable', 'string', Rule::in(array_keys(config('game.reforge.suffixes')))];
    }

    private function present(array $v): array
    {
        $v['items'] = array_map(fn ($o) => ['item' => new ItemResource($o['item'])] + array_diff_key($o, ['item' => 1]), $v['items']);

        return $v;
    }
}
