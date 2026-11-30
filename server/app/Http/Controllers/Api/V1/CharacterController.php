<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\Game\CharacterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CharacterController extends Controller
{
    public function __construct(private readonly CharacterService $characters) {}

    /** Your character. */
    public function show(Request $request): JsonResponse
    {
        return $this->result($request);
    }

    /** Claim the daily reward (gold and silver, once per UTC day). */
    public function daily(Request $request): JsonResponse
    {
        $reward = $this->characters->claimDaily($this->character($request));

        return $this->result($request, ['reward' => $reward]);
    }

    /** Training options: current value, cap and next cost for each stat. */
    public function training(Request $request): JsonResponse
    {
        return response()->json(['options' => $this->characters->trainingOptions($this->character($request))]);
    }

    /** Train one stat with the Sensei for silver. */
    public function train(Request $request): JsonResponse
    {
        $data = $request->validate(['stat' => ['required', Rule::in(array_keys(config('game.train')))]]);
        $res = $this->characters->train($this->character($request), $data['stat']);

        return $this->result($request, ['trained' => $res, 'options' => $this->characters->trainingOptions($this->character($request)->fresh())]);
    }
}
