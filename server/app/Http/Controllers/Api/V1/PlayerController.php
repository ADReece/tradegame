<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\FighterResource;
use App\Http\Resources\PlayerResource;
use App\Models\AttackLog;
use App\Models\Character;
use App\Models\User;
use App\Services\Game\PvpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Blood Ranks: rankings, profiles, attacks and the attack log. */
class PlayerController extends Controller
{
    public function __construct(private readonly PvpService $pvp) {}

    /** Players by rating, with whether you can attack each one. */
    public function rankings(Request $request): JsonResponse
    {
        $me = $this->character($request);
        $page = Character::with('user')->orderByDesc('rating')->orderByDesc('level')->paginate(50);

        return response()->json([
            'players' => collect($page->items())->map(fn (Character $c) => (new PlayerResource($c))->resolve() + [
                'can_attack' => $this->pvp->cannotAttack($me, $c) === null,
                'reason' => $this->pvp->cannotAttack($me, $c),
                'is_me' => $c->id === $me->id,
            ]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function show(string $name): JsonResponse
    {
        $user = User::where('name', $name)->firstOrFail();

        return response()->json(['player' => new PlayerResource($user->character()->with('user')->firstOrFail())]);
    }

    /**
     * Before attacking: both fighters' stats and gear side by side, what is at
     * stake, and the odds from simulating the fight. Changes nothing.
     */
    public function preview(Request $request, string $name): JsonResponse
    {
        $target = User::where('name', $name)->firstOrFail()->character ?? abort(404);
        $p = $this->pvp->preview($this->character($request), $target);

        return response()->json([
            'you' => new FighterResource($p['attacker']),
            'them' => new FighterResource($p['defender']),
            // Defenders fight from prepared ground: this is their defence in the fight.
            'them_fighting_def' => $p['defender_fighting_def'],
            'odds' => $p['odds'],
            'stakes' => $p['stakes'],
            'energy_cost' => $p['energy_cost'],
            'can_attack' => $p['can_attack'],
            'reason' => $p['reason'],
        ]);
    }

    /** Attack another player. */
    public function attack(Request $request, string $name): JsonResponse
    {
        $target = User::where('name', $name)->firstOrFail()->character ?? abort(404);
        $r = $this->pvp->attack($this->character($request), $target);

        return $this->result($request, ['outcome' => $r['outcome'], 'defender' => new PlayerResource($r['defender']), 'silver' => $r['silver'], 'rating_change' => $r['rating_change']], $r['log']);
    }

    /** Your recent fights, as attacker or defender. */
    public function attackLog(Request $request): JsonResponse
    {
        $id = $this->character($request)->id;
        $rows = AttackLog::with('attacker.user', 'defender.user')->where('attacker_id', $id)->orWhere('defender_id', $id)->latest('id')->limit(50)->get();

        return response()->json(['attacks' => $rows->map(fn (AttackLog $l) => [
            'id' => $l->id,
            'attacker' => $l->attacker?->name(),
            'defender' => $l->defender?->name(),
            'you_attacked' => $l->attacker_id === $id,
            'outcome' => $l->winner_id === null ? 'draw' : ($l->winner_id === $id ? 'won' : 'lost'),
            'silver' => (int) $l->silver,
            'rating_change' => $l->winner_id === $id ? $l->rating_change : -$l->rating_change,
            'at' => $l->created_at?->toIso8601String(),
        ])]);
    }
}
