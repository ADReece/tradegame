<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\RaidResource;
use App\Models\AdminAction;
use App\Models\Raid;
use App\Services\Game\InsightService;
use App\Services\Game\RaidService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Admin insight pages (crates, economy, levelling, bots) and raid triggers. Guarded by 'admin'. */
class AdminInsightController extends Controller
{
    public function __construct(private readonly InsightService $insights, private readonly RaidService $raids) {}

    public function crates(Request $request): JsonResponse
    {
        $q = $request->validate(['days' => 'nullable|integer|min:0|max:3650', 'who' => 'nullable|in:all,humans,bots']);

        return response()->json($this->insights->crates((int) ($q['days'] ?? 0), $q['who'] ?? 'all'));
    }

    public function economy(): JsonResponse
    {
        return response()->json($this->insights->economy());
    }

    public function levelling(): JsonResponse
    {
        return response()->json($this->insights->levelling());
    }

    public function bots(Request $request): JsonResponse
    {
        $q = $request->validate(['hours' => 'nullable|integer|min:1|max:168']);

        return response()->json($this->insights->bots((int) ($q['hours'] ?? 24)));
    }

    /** What's live, the most recent finished bosses, and the event types that can be started. */
    public function raids(Request $request): JsonResponse
    {
        $live = Raid::with('enemy')->where('status', 'active')->orderBy('id')->get();

        return response()->json([
            'live' => RaidResource::collection($live)->resolve($request),
            'recent' => Raid::with('enemy')->where('status', '<>', 'active')->latest('id')->limit(10)->get()
                ->map(fn (Raid $r) => ['id' => $r->id, 'kind' => $r->kind, 'label' => $r->title(), 'boss' => $r->enemy->name, 'status' => $r->status, 'raiders' => $r->participants()->count(), 'ended_at' => $r->ended_at?->toIso8601String()]),
            'events' => collect(config('game.raids.events'))->map(fn ($e, $k) => ['kind' => $k, 'label' => $e['label'], 'minutes' => $e['minutes']])->values(),
            'tiers' => collect(config('game.raids.tiers'))->map(fn ($t, $k) => ['tier' => $k, 'name' => $t['name'], 'min' => $t['min'], 'max' => $t['max']])->values(),
        ]);
    }

    public function summonWorld(Request $request): JsonResponse
    {
        $replace = (bool) ($request->validate(['replace' => 'boolean'])['replace'] ?? false);
        $raid = $this->raids->summonWorld($replace);
        $this->log($request, 'summon world boss', ['boss' => $raid->enemy->name, 'replace' => $replace]);

        return $this->raids($request);
    }

    public function startEvent(Request $request): JsonResponse
    {
        $q = $request->validate(['kind' => 'required|string', 'minutes' => 'nullable|integer|min:5|max:720', 'tier' => 'nullable|integer|min:1']);
        $raid = $this->raids->startEvent($q['kind'], $q['minutes'] ?? null, $q['tier'] ?? null);
        $this->log($request, 'start raid', ['kind' => $q['kind'], 'tier' => $q['tier'] ?? null, 'boss' => $raid->enemy->name, 'minutes' => $q['minutes'] ?? null]);

        return $this->raids($request);
    }

    public function endRaid(Request $request, Raid $raid): JsonResponse
    {
        $this->raids->end($raid);
        $this->log($request, 'end raid', ['kind' => $raid->kind, 'boss' => $raid->enemy->name]);

        return $this->raids($request);
    }

    private function log(Request $request, string $action, array $details): void
    {
        AdminAction::create(['admin_id' => $request->user()->id, 'target_id' => null, 'action' => $action, 'details' => $details]);
    }
}
