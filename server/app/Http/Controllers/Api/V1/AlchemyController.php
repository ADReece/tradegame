<?php

namespace App\Http\Controllers\Api\V1;

use App\Game\BattleLog;
use App\Services\Game\AlchemyService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Alchemy: brew herbs and reagents into elixirs that give timed buffs. */
#[Group('Alchemy', description: 'Brew reagents gathered by pets and on expeditions into elixirs. Drink elixirs with the inventory use endpoint.', weight: 46)]
class AlchemyController extends Controller
{
    public function __construct(private readonly AlchemyService $alchemy) {}

    /**
     * View recipes, reagents and active elixirs.
     *
     * Returns every recipe with its reagents (and how many you hold), how many you could brew now, your reagents, and the elixirs at work on you.
     */
    public function index(Request $request): JsonResponse
    {
        return response()->json($this->alchemy->view($this->character($request)));
    }

    /**
     * Brew elixirs.
     *
     * Spends the recipe's reagents and silver fee (times `quantity`) and puts the elixirs in your bags.
     */
    public function brew(Request $request): JsonResponse
    {
        $data = $request->validate([
            'recipe' => ['required', 'string', Rule::in(array_keys(config('game.alchemy.recipes')))],
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $log = new BattleLog;
        $this->alchemy->brew($this->character($request), $data['recipe'], (int) ($data['quantity'] ?? 1), $log);

        return $this->result($request, ['alchemy' => $this->alchemy->view($this->character($request))], $log);
    }
}
