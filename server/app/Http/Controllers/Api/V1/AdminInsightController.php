<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\RaidResource;
use App\Models\AdminAction;
use App\Models\Raid;
use App\Services\Game\InsightService;
use App\Services\Game\RaidService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Admin insight pages (crates, economy, levelling, bots) and raid triggers. Guarded by 'admin'. */
#[Group('Admin — Insights & Raids', description: 'Admin analytics for crates, economy, levelling, and bot activity, plus manual raid/world boss controls.', weight: 140)]
class AdminInsightController extends Controller
{
    public function __construct(private readonly InsightService $insights, private readonly RaidService $raids) {}

    /**
     * Get crate opening analytics.
     *
     * Returns crate drop statistics filtered by optional `days` lookback (`0` = all time) and `who` (`all`, `humans`, or `bots`).
     */
    public function crates(Request $request): JsonResponse
    {
        $q = $request->validate(['days' => 'nullable|integer|min:0|max:3650', 'who' => 'nullable|in:all,humans,bots']);

        return response()->json($this->insights->crates((int) ($q['days'] ?? 0), $q['who'] ?? 'all'));
    }

    /**
     * Get economy analytics.
     *
     * Returns silver/gold supply, sinks, faucets, auction volume, and exchange activity metrics.
     */
    public function economy(): JsonResponse
    {
        return response()->json($this->insights->economy());
    }

    /**
     * Get player levelling analytics.
     *
     * Returns level distribution and progression pace metrics across characters.
     */
    public function levelling(): JsonResponse
    {
        return response()->json($this->insights->levelling());
    }

    /**
     * Get bot activity analytics.
     *
     * Returns automated bot behavior and economy impact over the past `hours` (1–168, default 24).
     */
    public function bots(Request $request): JsonResponse
    {
        $q = $request->validate(['hours' => 'nullable|integer|min:1|max:168']);

        return response()->json($this->insights->bots((int) ($q['hours'] ?? 24)));
    }

    /**
     * List live and recent raids for admin control.
     *
     * Returns active raids, the 10 most recent finished raids, available event kinds, and configured level tiers.
     */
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

    /**
     * Summon a world boss.
     *
     * Spawns a new world boss immediately. Pass `replace: true` to replace an already-active world boss.
     */
    public function summonWorld(Request $request): JsonResponse
    {
        $replace = (bool) ($request->validate(['replace' => 'boolean'])['replace'] ?? false);
        $raid = $this->raids->summonWorld($replace);
        $this->log($request, 'summon world boss', ['boss' => $raid->enemy->name, 'replace' => $replace]);

        return $this->raids($request);
    }

    /**
     * Start a scheduled raid event immediately.
     *
     * Launches a raid event of the specified `kind`, optionally overriding duration (`minutes`) and target `tier`.
     */
    public function startEvent(Request $request): JsonResponse
    {
        $q = $request->validate(['kind' => 'required|string', 'minutes' => 'nullable|integer|min:5|max:720', 'tier' => 'nullable|integer|min:1']);
        $raid = $this->raids->startEvent($q['kind'], $q['minutes'] ?? null, $q['tier'] ?? null);
        $this->log($request, 'start raid', ['kind' => $q['kind'], 'tier' => $q['tier'] ?? null, 'boss' => $raid->enemy->name, 'minutes' => $q['minutes'] ?? null]);

        return $this->raids($request);
    }

    /**
     * End an active raid early.
     *
     * Terminates the specified raid and settles its state.
     */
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
