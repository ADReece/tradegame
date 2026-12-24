<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\BalanceVersion;
use App\Services\Game\BalanceAdminService;
use App\Services\Game\SimulatorService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The balance editor and simulator. Guarded by 'admin'. */
#[Group('Admin — Balance & Simulator', description: 'Live game balance draft editor, version publishing/rollback, content recalculation, and Monte Carlo combat/economy simulator.', weight: 145)]
class AdminBalanceController extends Controller
{
    public function __construct(private readonly BalanceAdminService $balance, private readonly SimulatorService $sim) {}

    /**
     * Get live balance settings, draft, and version history.
     *
     * Returns the balance schema, current live overrides, any unpublished draft, and previously published balance versions.
     */
    public function show(): JsonResponse
    {
        return response()->json($this->balance->view());
    }

    /**
     * Save balance draft overrides.
     *
     * Stores draft balance parameter `values` without publishing them to live gameplay.
     */
    public function saveDraft(Request $request): JsonResponse
    {
        $q = $request->validate(['values' => 'present|array']);
        $this->balance->saveDraft($request->user(), $q['values']);

        return response()->json($this->balance->view());
    }

    /**
     * Discard the unpublished balance draft.
     *
     * Deletes the current draft and reverts editor state to the live balance version.
     */
    public function discardDraft(): JsonResponse
    {
        $this->balance->discardDraft();

        return response()->json($this->balance->view());
    }

    /**
     * Publish the current balance draft.
     *
     * Promotes the saved draft to a new live balance version with an optional release `note`.
     */
    public function publish(Request $request): JsonResponse
    {
        $q = $request->validate(['note' => 'nullable|string|max:255']);
        $this->balance->publish($request->user(), $q['note'] ?? null);

        return response()->json($this->balance->view());
    }

    /**
     * Restore a previously published balance version.
     *
     * Publishes a new version copying the overrides from the specified historical published `BalanceVersion`.
     */
    public function restore(Request $request, BalanceVersion $version): JsonResponse
    {
        abort_unless($version->status === BalanceVersion::PUBLISHED, 404);
        $this->balance->restore($request->user(), $version);

        return response()->json($this->balance->view());
    }

    /**
     * Preview recalculated item and enemy stats.
     *
     * Shows how the current balance settings would alter generated item and creature stats before applying them.
     */
    public function contentPreview(): JsonResponse
    {
        return response()->json($this->balance->contentPreview());
    }

    /**
     * Recalculate stored item and enemy stats.
     *
     * Applies the active balance curves to persisted game content tables.
     */
    public function recalculate(Request $request): JsonResponse
    {
        return response()->json($this->balance->recalculate($request->user()));
    }

    /**
     * Run a balance comparison simulation.
     *
     * Runs deterministic Monte Carlo simulations for a `scenario` comparing 1–2 balance configurations (`default`, `live`, `draft`, or a version ID), with optional parameter `sweep`.
     */
    public function simulate(Request $request): JsonResponse
    {
        $q = $request->validate([
            'scenario' => 'required|in:'.implode(',', array_keys(SimulatorService::SCENARIOS)),
            'params' => 'present|array',
            'runs' => 'required|integer|min:1',
            'seed' => 'nullable|integer|min:0|max:2147483647',
            'sides' => 'required|array|min:1|max:2',
            'sides.*' => ['required', 'regex:/^(default|live|draft|\d+)$/'],
            'sweep' => 'nullable|array',
            'sweep.path' => 'required_with:sweep|string',
            'sweep.key' => 'nullable|string',
            'sweep.values' => 'required_with:sweep|array|min:1|max:12',
            'sweep.values.*' => 'numeric',
        ]);

        return response()->json($this->sim->compare($q['scenario'], $q['params'], (int) $q['runs'], $q['seed'] ?? null, $q['sides'], $q['sweep'] ?? null));
    }
}
