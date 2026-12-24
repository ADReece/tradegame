<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\ItemResource;
use App\Services\Game\PetService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Pets: their levels and missions. */
#[Group('Pets', description: 'View owned pets, dispatch pets on timed missions, and collect completed mission rewards.', weight: 45)]
class PetController extends Controller
{
    public function __construct(private readonly PetService $pets) {}

    /**
     * List pets and active missions.
     *
     * Returns owned pets, active or completed missions, and available mission durations.
     */
    public function index(Request $request): JsonResponse
    {
        return response()->json($this->present($this->pets->view($this->character($request))));
    }

    /**
     * Send a pet on a mission.
     *
     * Dispatches a pet from your bags for the chosen duration (`minutes`). If `pet_level` is omitted, sends the highest-level copy of that pet in your bags.
     */
    public function send(Request $request): JsonResponse
    {
        $data = $request->validate($this->copyRules() + ['item_id' => ['required', 'integer'], 'minutes' => ['required', 'integer']]);
        $c = $this->character($request);
        // Without a pet_level, send the best copy of that pet in your bags.
        $copy = isset($data['pet_level']) ? ['plus' => (int) ($data['plus'] ?? 0), 'pet_level' => (int) $data['pet_level'], 'pet_xp' => (int) ($data['pet_xp'] ?? 0)]
            : (app(\App\Services\Game\InventoryService::class)->bestCopy($c, (int) $data['item_id'], isset($data['plus']) ? (int) $data['plus'] : null) ?? ['plus' => 0, 'pet_level' => 1, 'pet_xp' => 0]);
        $m = $this->pets->send($c, (int) $data['item_id'], $copy['plus'], $copy['pet_level'], $copy['pet_xp'], (int) $data['minutes']);

        return $this->result($request, ['mission' => ['id' => $m->id, 'ends_at' => $m->ends_at->toIso8601String()], 'pets' => $this->present($this->pets->view($this->character($request)))], status: 201);
    }

    /**
     * Collect completed pet missions.
     *
     * Claims XP and rewards for all pets whose missions have finished and returns them to your bags.
     */
    public function collect(Request $request): JsonResponse
    {
        $done = $this->pets->collect($this->character($request));

        return $this->result($request, [
            'collected' => array_map(fn ($d) => ['id' => $d['id'], 'pet' => new ItemResource($d['pet']), 'rewards' => $d['rewards']], $done),
            'pets' => $this->present($this->pets->view($this->character($request))),
        ]);
    }

    private function copyRules(): array
    {
        return [
            'item_id' => ['sometimes', 'integer'],
            'plus' => ['sometimes', 'integer', 'min:0', 'max:'.config('game.workshop.max_plus')],
            'pet_level' => ['sometimes', 'integer', 'min:1', 'max:'.config('game.pets.max_level')],
            'pet_xp' => ['sometimes', 'integer', 'min:0'],
        ];
    }

    private function present(array $v): array
    {
        $v['pets'] = array_map(fn ($p) => ['item' => new ItemResource($p['item'])] + array_diff_key($p, ['item' => 1]), $v['pets']);
        $v['missions'] = collect($v['missions'])->map(fn ($m) => ['pet' => new ItemResource($m['pet'])] + array_diff_key($m, ['pet' => 1]))->all();

        return $v;
    }
}
