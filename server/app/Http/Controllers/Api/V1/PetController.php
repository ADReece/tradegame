<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\ItemResource;
use App\Services\Game\PetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Pets: levels and missions. */
class PetController extends Controller
{
    public function __construct(private readonly PetService $pets) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->present($this->pets->view($this->character($request))));
    }

    /** Level up for gold: {slot: "pet"} for your worn pet, or {item_id, plus, pet_level, pet_xp} for one in your bags. */
    public function level(Request $request): JsonResponse
    {
        $data = $request->validate($this->copyRules() + ['slot' => ['sometimes', 'in:pet']]);
        $c = $this->character($request);
        $copy = ! isset($data['slot']) && ! isset($data['pet_level']) && isset($data['item_id'])
            ? (app(\App\Services\Game\InventoryService::class)->bestCopy($c, (int) $data['item_id'], isset($data['plus']) ? (int) $data['plus'] : null) ?? [])
            : [];
        $r = $this->pets->levelUp($c, isset($data['slot']), isset($data['item_id']) ? (int) $data['item_id'] : null, (int) ($copy['plus'] ?? $data['plus'] ?? 0), (int) ($copy['pet_level'] ?? $data['pet_level'] ?? 1), (int) ($copy['pet_xp'] ?? $data['pet_xp'] ?? 0));

        return $this->result($request, ['levelled' => ['item' => new ItemResource($r['item']), 'from' => $r['from'], 'to' => $r['to'], 'gold' => $r['gold']], 'pets' => $this->present($this->pets->view($this->character($request)))]);
    }

    /** Send a pet from your bags on a mission. */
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

    /** Collect every pet that has come back. */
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
