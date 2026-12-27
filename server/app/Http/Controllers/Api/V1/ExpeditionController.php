<?php

namespace App\Http\Controllers\Api\V1;

use App\Game\BattleLog;
use App\Services\Game\ExpeditionService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Expeditions: go away for a while, safe from attack, and come back with reagents and more. */
#[Group('Expeditions', description: 'Set off on a timed expedition (no hunting, raids, PvP or training while away, and nobody can attack you), then come home to collect reagents, silver, experience and sometimes a crate.', weight: 47)]
class ExpeditionController extends Controller
{
    public function __construct(private readonly ExpeditionService $expeditions) {}

    /**
     * View expedition lengths, costs and your current expedition.
     *
     * Costs are in gold, or in silver at the exchange's current fair price for gold.
     */
    public function index(Request $request): JsonResponse
    {
        return response()->json($this->expeditions->view($this->character($request)));
    }

    /**
     * Set off on an expedition.
     *
     * Pays for an expedition of `minutes` (one of the listed lengths) in `currency` (`gold` or `silver`). Collects a finished earlier expedition first.
     */
    public function start(Request $request): JsonResponse
    {
        $data = $request->validate([
            'minutes' => ['required', 'integer', Rule::in(ExpeditionService::durations())],
            'currency' => ['sometimes', Rule::in(['gold', 'silver'])],
        ]);
        $log = new BattleLog;
        $e = $this->expeditions->start($this->character($request), (int) $data['minutes'], $data['currency'] ?? 'gold', $log);

        return $this->result($request, ['expedition' => $this->expeditions->present($e)], $log, 201);
    }

    /**
     * Come home.
     *
     * Collects a finished expedition. Pass `early: true` to cut one short: there is no refund, and you keep only part of what was found so far.
     */
    public function home(Request $request): JsonResponse
    {
        $data = $request->validate(['early' => ['sometimes', 'boolean']]);
        $log = new BattleLog;
        $rewards = $this->expeditions->comeHome($this->character($request), (bool) ($data['early'] ?? false), $log);

        return $this->result($request, ['rewards' => $rewards, 'expeditions' => $this->expeditions->view($this->character($request))], $log);
    }
}
