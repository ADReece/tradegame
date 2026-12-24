<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\EnemyResource;
use App\Models\Character;
use App\Services\Game\HuntService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Hunting in two steps: search to find an enemy and see your odds against it,
 * then fight it or flee.
 */
#[Group('Hunting & Encounters', description: 'PvE creature hunting, combat resolution, fleeing, calls for help, and cooperative encounters.', weight: 50)]
class HuntController extends Controller
{
    public function __construct(private readonly HuntService $hunts) {}

    /**
     * Get your current hunt encounter.
     *
     * Returns the enemy you are currently facing (with odds), any recently finished cooperative fight you participated in, and your effective hunting energy costs.
     */
    public function show(Request $request): JsonResponse
    {
        $c = $this->character($request);
        $current = $this->hunts->current($c);

        // 'ended': a fight of yours someone else finished, and what you got (for screens that missed the live update).
        return $this->result($request, [
            'encounter' => $this->encounter($current),
            'ended' => $current ? null : $this->ended($c),
            // What hunting costs you (after pet bonuses), for the page header.
            'energy' => $this->hunts->energyCosts($c),
        ]);
    }

    /**
     * Search the wilds for an enemy.
     *
     * Free action that spawns a level-appropriate creature and returns your combat odds. Calling again while already in an encounter returns the same enemy.
     */
    public function search(Request $request): JsonResponse
    {
        return $this->result($request, ['encounter' => $this->encounter($this->hunts->search($this->character($request)))]);
    }

    /**
     * Fight the current encounter enemy.
     *
     * Spends energy to engage the enemy you found. Returns combat rounds, rewards, live fight feed, and the remaining encounter state (or `outcome: "ended"` if another player finished it first).
     */
    public function fight(Request $request): JsonResponse
    {
        $c = $this->character($request);
        // Someone else finished it just before you swung: show how it ended rather than an error.
        if (! $this->hunts->current($c) && ($ended = $this->ended($c))) {
            return $this->result($request, ['outcome' => 'ended', 'ended' => $ended, 'encounter' => null]);
        }
        $r = $this->hunts->fight($c);

        return $this->result($request, [
            'outcome' => $r['outcome'],
            'enemy' => new EnemyResource($r['enemy']),
            'rounds' => $r['rounds'],
            'rewards' => $r['rewards'],
            // The fight's live log: everyone's bouts, newest first.
            'feed' => $r['feed'],
            // Still standing (wounded) after a loss or escape; null once it falls.
            'encounter' => $this->encounter($r['encounter']),
        ], $r['log']);
    }

    /**
     * List joinable cooperative encounters.
     *
     * Returns active encounters started by your party members or opened to the realm via Call for Help.
     */
    public function joinable(Request $request): JsonResponse
    {
        return response()->json(['encounters' => $this->hunts->joinable($this->character($request))]);
    }

    /**
     * Join another player's encounter.
     *
     * Enters an eligible party or open call-for-help encounter so you can strike it on your next fight call.
     */
    public function join(Request $request, int $encounter): JsonResponse
    {
        return $this->result($request, ['encounter' => $this->encounter($this->hunts->join($this->character($request), $encounter))]);
    }

    /**
     * Call for help on your current encounter.
     *
     * Opens your active hunt encounter to all players and broadcasts an announcement in world chat.
     */
    public function help(Request $request): JsonResponse
    {
        $this->hunts->callForHelp($this->character($request));

        return $this->result($request, ['encounter' => $this->encounter($this->hunts->current($this->character($request)))]);
    }

    /**
     * Flee from the current encounter.
     *
     * Abandons the enemy you are facing at a small energy cost.
     */
    public function flee(Request $request): JsonResponse
    {
        $enemy = $this->hunts->flee($this->character($request));

        return $this->result($request, ['fled' => new EnemyResource($enemy)]);
    }

    private function ended(Character $c): ?array
    {
        $e = $this->hunts->endedFor($c);

        return $e ? ['enemy' => new EnemyResource($e['enemy'])] + array_diff_key($e, ['enemy' => 1]) : null;
    }

    private function encounter(?array $e): ?array
    {
        return $e ? ['enemy' => new EnemyResource($e['enemy'])] + array_diff_key($e, ['enemy' => 1]) : null;
    }
}
