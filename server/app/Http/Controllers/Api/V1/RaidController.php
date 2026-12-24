<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\ItemResource;
use App\Http\Resources\RaidResource;
use App\Models\Item;
use App\Models\Raid;
use App\Models\RaidParticipant;
use App\Services\Game\RaidService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Raids & World Bosses', description: 'Active world boss, scheduled tier raid events, loot tables, schedule, and raid boss strikes.', weight: 100)]
class RaidController extends Controller
{
    public function __construct(private readonly RaidService $raids) {}

    /**
     * Get active raids, world boss, tier loot, and schedule.
     *
     * Returns the live world boss, active scheduled raids for your level tier (plus any you joined), your tier's loot table, upcoming event time, recent results, and raid strike energy cost.
     */
    public function index(Request $request): JsonResponse
    {
        $this->raids->tick();
        $me = $this->character($request);
        $tier = RaidService::tierFor((int) $me->level);
        $joined = RaidParticipant::where('character_id', $me->id)->pluck('raid_id')->all();
        $live = $this->raids->activeEvents()->filter(fn (Raid $r) => (int) $r->tier === $tier || in_array($r->id, $joined, true))->values();
        $next = $this->raids->nextEvent();
        $last = Raid::where('kind', '<>', 'world')->where('tier', $tier)->where('status', '<>', 'active')->latest('scheduled_for')->first();
        // The last world boss and raid you fought, for a day after they ended: how they went and what you got.
        $fought = fn (bool $world) => Raid::where('kind', $world ? '=' : '<>', 'world')->where('status', '<>', 'active')->where('ended_at', '>', now()->subDay())
            ->whereHas('participants', fn ($q) => $q->where('character_id', $me->id))->latest('ended_at')->latest('id')->first();
        $lastWorld = $fought(true);
        $lastRaid = $fought(false);
        $cfg = config("game.raids.tiers.$tier");
        $gear = Item::where('raid_tier', $tier)->orderBy('slot')->orderBy('name')->get();
        $events = [];
        foreach (config('game.raids.events') as $kind => $ev) {
            $events[] = ['kind' => $kind, 'label' => $ev['label'], 'times' => $ev['times'], 'days' => $ev['days'], 'minutes' => $ev['minutes']];
        }

        return response()->json([
            'world' => ($w = $this->raids->world()) ? new RaidResource($w) : null,
            'events' => RaidResource::collection($live),
            'tier' => [
                'tier' => $tier, 'name' => $cfg['name'], 'min' => $cfg['min'], 'max' => $cfg['max'],
                'bosses' => ['daily' => $cfg['bosses'], 'weekly' => $cfg['bosses'] + config('game.raids.weekly_extra')],
                'loot' => [
                    'epics' => ItemResource::collection($gear->where('source', 'raid')->where('rarity', '<', 5)->values()),
                    'legendary' => ItemResource::collection($gear->where('source', 'raid')->where('rarity', 5)->values()),
                    'weekly' => ItemResource::collection($gear->where('source', 'weekly')->values()),
                    'legendary_pct' => config('game.raids.legendary_per_mille') / 10,
                    'weekly_legendary_pct' => config('game.raids.weekly_legendary_per_mille') / 10,
                    'epic_min_share_pct' => config('game.raids.epic_min_share_pct'),
                ],
            ],
            'next' => $next ? ['kind' => $next['kind'], 'label' => config("game.raids.events.{$next['kind']}.label"), 'starts_at' => $next['start']->toIso8601String()] : null,
            'last' => $last ? new RaidResource($last) : null,
            'last_world' => $lastWorld ? new RaidResource($lastWorld) : null,
            'last_raid' => $lastRaid ? new RaidResource($lastRaid) : null,
            'schedule' => ['timezone' => config('game.raids.timezone'), 'events' => $events],
            'energy_cost' => config('game.energy.raid'),
        ]);
    }

    /**
     * Strike an active raid or world boss.
     *
     * Spends raid energy to land three 150%-damage blows against the boss while taking one counter-hit. Returns damage dealt, updated raid state, and battle log.
     */
    public function strike(Request $request, Raid $raid): JsonResponse
    {
        $r = $this->raids->strike($this->character($request), $raid);

        return $this->result($request, ['raid' => new RaidResource($r['raid']->fresh()), 'damage' => $r['damage']], $r['log']);
    }
}
