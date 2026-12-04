<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\EnemyResource;
use App\Models\Character;
use App\Services\Game\HuntService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Hunting in two steps: search to find an enemy and see your odds against it,
 * then fight it or flee.
 */
class HuntController extends Controller
{
    public function __construct(private readonly HuntService $hunts) {}

    /** The enemy you are facing, if any, with your odds. */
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

    /** Search the wilds. Free; shows what you found and your odds. Searching again shows the same enemy. */
    public function search(Request $request): JsonResponse
    {
        return $this->result($request, ['encounter' => $this->encounter($this->hunts->search($this->character($request)))]);
    }

    /** Fight the enemy you found. */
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

    /** Fights you can join: ones your party is in, and calls for help. */
    public function joinable(Request $request): JsonResponse
    {
        return response()->json(['encounters' => $this->hunts->joinable($this->character($request))]);
    }

    /** Join someone else's fight. */
    public function join(Request $request, int $encounter): JsonResponse
    {
        return $this->result($request, ['encounter' => $this->encounter($this->hunts->join($this->character($request), $encounter))]);
    }

    /** Open your fight to everyone and announce it in world chat. */
    public function help(Request $request): JsonResponse
    {
        $this->hunts->callForHelp($this->character($request));

        return $this->result($request, ['encounter' => $this->encounter($this->hunts->current($this->character($request)))]);
    }

    /** Walk away from the enemy you found (costs a little energy). */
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
