<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\Game\CharacterService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Character', description: 'Character state, daily rewards, and Sensei stat training.', weight: 30)]
class CharacterController extends Controller
{
    public function __construct(private readonly CharacterService $characters) {}

    /**
     * Get your character.
     *
     * Returns your character's current stats, balances, equipped gear, active effects, and regeneration schedule.
     */
    public function show(Request $request): JsonResponse
    {
        return $this->result($request);
    }

    /**
     * Claim the daily reward.
     *
     * Grants daily gold and silver once per UTC day. Returns `422` if already claimed today.
     */
    public function daily(Request $request): JsonResponse
    {
        $reward = $this->characters->claimDaily($this->character($request));

        return $this->result($request, ['reward' => $reward]);
    }

    /**
     * List Sensei training options.
     *
     * Returns each trainable stat's current value, cap, and silver cost for the next point.
     */
    public function training(Request $request): JsonResponse
    {
        return response()->json(['options' => $this->characters->trainingOptions($this->character($request))]);
    }

    /**
     * Train a base stat with the Sensei.
     *
     * Spends silver to permanently increase one character stat (`atk`, `def`, `max_hp`, or `max_energy`).
     */
    public function train(Request $request): JsonResponse
    {
        $data = $request->validate(['stat' => ['required', Rule::in(array_keys(config('game.train')))]]);
        $res = $this->characters->train($this->character($request), $data['stat']);

        return $this->result($request, ['trained' => $res, 'options' => $this->characters->trainingOptions($this->character($request)->fresh())]);
    }
}
