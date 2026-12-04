<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\BalanceVersion;
use App\Services\Game\BalanceAdminService;
use App\Services\Game\SimulatorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The balance editor and simulator. Guarded by 'admin'. */
class AdminBalanceController extends Controller
{
    public function __construct(private readonly BalanceAdminService $balance, private readonly SimulatorService $sim) {}

    public function show(): JsonResponse
    {
        return response()->json($this->balance->view());
    }

    public function saveDraft(Request $request): JsonResponse
    {
        $q = $request->validate(['values' => 'present|array']);
        $this->balance->saveDraft($request->user(), $q['values']);

        return response()->json($this->balance->view());
    }

    public function discardDraft(): JsonResponse
    {
        $this->balance->discardDraft();

        return response()->json($this->balance->view());
    }

    public function publish(Request $request): JsonResponse
    {
        $q = $request->validate(['note' => 'nullable|string|max:255']);
        $this->balance->publish($request->user(), $q['note'] ?? null);

        return response()->json($this->balance->view());
    }

    public function restore(Request $request, BalanceVersion $version): JsonResponse
    {
        abort_unless($version->status === BalanceVersion::PUBLISHED, 404);
        $this->balance->restore($request->user(), $version);

        return response()->json($this->balance->view());
    }

    public function contentPreview(): JsonResponse
    {
        return response()->json($this->balance->contentPreview());
    }

    public function recalculate(Request $request): JsonResponse
    {
        return response()->json($this->balance->recalculate($request->user()));
    }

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
