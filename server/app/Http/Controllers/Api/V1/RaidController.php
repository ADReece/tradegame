<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\RaidResource;
use App\Models\Raid;
use App\Services\Game\RaidService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RaidController extends Controller
{
    public function __construct(private readonly RaidService $raids) {}

    /** The world boss, any live raid events, the next event and the last result. */
    public function index(): JsonResponse
    {
        $this->raids->tick();
        $next = $this->raids->nextEvent();
        $last = $this->raids->lastEvent();
        $events = [];
        foreach (config('game.raids.events') as $kind => $ev) {
            $events[] = ['kind' => $kind, 'label' => $ev['label'], 'times' => $ev['times'], 'days' => $ev['days'], 'minutes' => $ev['minutes']];
        }

        return response()->json([
            'world' => ($w = $this->raids->world()) ? new RaidResource($w) : null,
            'events' => RaidResource::collection($this->raids->activeEvents()),
            'next' => $next ? ['kind' => $next['kind'], 'label' => config("game.raids.events.{$next['kind']}.label"), 'starts_at' => $next['start']->toIso8601String()] : null,
            'last' => $last ? new RaidResource($last) : null,
            'schedule' => ['timezone' => config('game.raids.timezone'), 'events' => $events],
            'energy_cost' => config('game.energy.raid'),
        ]);
    }

    /** Strike a raid boss: three blows at 150% damage, it hits back once. */
    public function strike(Request $request, Raid $raid): JsonResponse
    {
        $r = $this->raids->strike($this->character($request), $raid);

        return $this->result($request, ['raid' => new RaidResource($r['raid']->fresh()), 'damage' => $r['damage']], $r['log']);
    }
}
