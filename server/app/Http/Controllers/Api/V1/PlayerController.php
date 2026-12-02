<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\PlayerAttacked;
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

        $revengeIds = $this->pvp->openRevengeIds($me);

        return response()->json([
            'players' => collect($page->items())->map(function (Character $c) use ($me, $revengeIds) {
                $reason = $this->pvp->cannotAttack($me, $c, $revengeIds);

                return (new PlayerResource($c))->resolve() + ['can_attack' => $reason === null, 'reason' => $reason, 'is_me' => $c->id === $me->id];
            }),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /**
     * A player's profile: level, rank, stats, gear and bonuses, their PvP
     * record, and whether you can attack them.
     */
    public function show(Request $request, string $name): JsonResponse
    {
        $c = User::where('name', $name)->firstOrFail()->character()->with('user', 'equipped.item')->firstOrFail();
        $me = $this->character($request);
        $fights = AttackLog::where(fn ($q) => $q->where('attacker_id', $c->id)->orWhere('defender_id', $c->id));
        $total = (clone $fights)->count();
        $wins = (clone $fights)->where('winner_id', $c->id)->count();
        $draws = (clone $fights)->whereNull('winner_id')->count();
        $why = $c->id === $me->id ? 'This is you.' : $this->pvp->cannotAttack($me, $c);

        return response()->json(['player' => (new FighterResource($c))->resolve($request) + [
            'id' => $c->id,
            'is_me' => $c->id === $me->id,
            'rank' => Character::where('rating', '>', $c->rating)->count() + 1,
            'pvp' => ['wins' => $wins, 'losses' => $total - $wins - $draws, 'draws' => $draws],
            'joined_at' => $c->created_at?->toIso8601String(),
            'last_seen_at' => $c->last_seen_at?->toIso8601String(),
            'shield_until' => $c->isShielded() ? $c->shield_until?->toIso8601String() : null,
            'can_attack' => $why === null,
            'reason' => $why,
        ]]);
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
            'you_fighting_atk' => $p['attacker_fighting_atk'],
            // They attacked you recently, so this is revenge (or null).
            'revenge' => $p['revenge'],
            'odds' => $p['odds'],
            // Each side's chance to land a swing and to dodge, parry or block the other's.
            'combat' => $p['combat'],
            'stakes' => $p['stakes'],
            'energy_cost' => $p['energy_cost'],
            'can_attack' => $p['can_attack'],
            'reason' => $p['reason'],
            'your_shield_until' => $p['your_shield_until'],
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
            'was_revenge' => $l->revenge_of_id !== null,
            // Attacks on you that you can still strike back for.
            'revenge_until' => $l->defender_id === $id && $l->revengeOpen() ? $l->revenge_until->toIso8601String() : null,
        ])]);
    }

    /** Attacks on you that you can still take revenge for, newest first. */
    public function revenge(Request $request): JsonResponse
    {
        $rows = AttackLog::with('attacker.user', 'defender.user')->where('defender_id', $this->character($request)->id)
            ->whereNull('revenged_at')->where('revenge_until', '>', now())->latest('id')->limit(10)->get();

        return response()->json(['attacks' => $rows->map(fn (AttackLog $l) => PlayerAttacked::payload($l))]);
    }
}
