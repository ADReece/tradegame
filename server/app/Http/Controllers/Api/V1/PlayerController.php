<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\FighterResource;
use App\Http\Resources\PlayerResource;
use App\Models\AttackLog;
use App\Models\Character;
use App\Models\PendingAttack;
use App\Models\User;
use App\Services\Game\GuildService;
use App\Services\Game\PvpService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Blood Ranks: rankings, profiles, attacks and the attack log. */
#[Group('PvP & Blood Ranks', description: 'Player rankings, profiles, attack previews, PvP attacks, counter-attack windows, and combat history.', weight: 70)]
class PlayerController extends Controller
{
    public function __construct(private readonly PvpService $pvp) {}

    /**
     * List player rankings (Blood Ranks).
     *
     * Paginated player rankings ordered by `rating` (default) or `level`, including whether you can attack each player. Pass `page=me` to jump to your own page, or `in_range=1` to filter to players within PvP level range.
     */
    public function rankings(Request $request): JsonResponse
    {
        $f = $request->validate([
            'sort' => ['nullable', 'in:rating,level'],
            'page' => ['nullable', 'regex:/^([1-9][0-9]*|me)$/'],
            'per_page' => ['nullable', 'integer', 'between:10,100'],
            'in_range' => ['nullable', 'boolean'],
        ]);
        $me = $this->character($request);
        $first = $f['sort'] ?? 'rating';
        $then = $first === 'rating' ? 'level' : 'rating';
        $per = (int) ($f['per_page'] ?? 50);
        $range = (int) config('game.pvp.level_range');
        $low = max(1, $me->level - $range);
        $high = $me->level + $range;
        $base = fn () => Character::query()
            ->whereHas('user', fn ($q) => $q->notExchangeBroker())
            ->when($request->boolean('in_range'), fn ($q) => $q->whereBetween('level', [$low, $high]));

        // Where you stand in this order (ties broken by who joined first).
        $myRank = $base()->where(fn ($q) => $q->where($first, '>', $me->$first)
            ->orWhere(fn ($q) => $q->where($first, $me->$first)->where($then, '>', $me->$then))
            ->orWhere(fn ($q) => $q->where($first, $me->$first)->where($then, $me->$then)->where('id', '<', $me->id)))->count() + 1;
        $myPage = intdiv($myRank - 1, $per) + 1;
        $pageNo = ($f['page'] ?? '1') === 'me' ? $myPage : (int) ($f['page'] ?? 1);

        $page = $base()->with('user')->orderByDesc($first)->orderByDesc($then)->orderBy('id')->paginate($per, ['*'], 'page', $pageNo);
        $busy = $this->pvp->busyIds();
        $offset = ($page->currentPage() - 1) * $per;

        return response()->json([
            'players' => collect($page->items())->values()->map(function (Character $c, int $i) use ($me, $busy, $offset) {
                $reason = $this->pvp->cannotAttack($me, $c, $busy);

                return (new PlayerResource($c))->resolve() + ['rank' => $offset + $i + 1, 'can_attack' => $reason === null, 'reason' => $reason, 'is_me' => $c->id === $me->id];
            }),
            'energy_cost' => (int) config('game.energy.pvp'),
            'meta' => [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'per_page' => $per,
                'sort' => $first, 'my_rank' => $myRank, 'my_page' => $myPage, 'level_range' => ['min' => $low, 'max' => $high],
            ],
        ]);
    }

    /**
     * View a player's public profile.
     *
     * Returns level, rank, effective stats, equipped gear, active effects, PvP win/loss/draw record, guild membership, shield status, and whether you can attack them.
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
            'rank' => Character::whereHas('user', fn ($q) => $q->notExchangeBroker())->where('rating', '>', $c->rating)->count() + 1,
            'pvp' => ['wins' => $wins, 'losses' => $total - $wins - $draws, 'draws' => $draws],
            'guild' => $c->guild ? ['name' => $c->guild->name, 'tag' => $c->guild->tag, 'rank' => $c->guild_rank, 'at_war_with_you' => GuildService::atWar($me, $c)] : null,
            'joined_at' => $c->created_at?->toIso8601String(),
            'last_seen_at' => $c->last_seen_at?->toIso8601String(),
            'shield_until' => $c->isShielded() ? $c->shield_until?->toIso8601String() : null,
            'can_attack' => $why === null,
            'reason' => $why,
            'energy_cost' => (int) config('game.energy.pvp'),
        ]]);
    }

    /**
     * Preview a PvP attack.
     *
     * Compares both fighters' stats and gear side by side, shows silver/rating stakes and simulated win odds, and indicates whether a counter window applies. Has no side effects.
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
            // If they can counter: how long they get and the boost it gives them (or null).
            'counter' => $p['counter'],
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

    /**
     * Attack another player.
     *
     * Initiates a PvP fight against the named player. Returns either the immediate fight result or a `pending` payload while the defender has a brief counter window (resolve via `POST /v1/attacks/{id}/resolve`).
     */
    public function attack(Request $request, string $name): JsonResponse
    {
        $target = User::where('name', $name)->firstOrFail()->character ?? abort(404);

        return $this->fightResult($request, $this->pvp->attack($this->character($request), $target));
    }

    /**
     * Resolve a pending PvP attack.
     *
     * Finalizes and returns the combat result once the defender's counter window has elapsed.
     */
    public function resolve(Request $request, int $id): JsonResponse
    {
        $me = $this->character($request);
        $p = PendingAttack::where(fn ($q) => $q->where('attacker_id', $me->id)->orWhere('defender_id', $me->id))->findOrFail($id);

        return $this->fightResult($request, $this->pvp->resolve($p));
    }

    /**
     * Counter an incoming PvP attack.
     *
     * Defender action to actively counter a pending attack before its counter window expires, resolving the fight immediately with a counter bonus.
     */
    public function counter(Request $request, int $id): JsonResponse
    {
        $me = $this->character($request);
        $p = PendingAttack::where('defender_id', $me->id)->findOrFail($id);

        return $this->fightResult($request, $this->pvp->counter($me, $p));
    }

    /**
     * List incoming counterable attacks.
     *
     * Returns open pending PvP attacks targeting you whose counter window is still active.
     */
    public function incoming(Request $request): JsonResponse
    {
        $rows = PendingAttack::open()->where('defender_id', $this->character($request)->id)->where('resolves_at', '>', now())->latest('id')->get();

        return response()->json(['attacks' => $rows->map(fn (PendingAttack $p) => $this->pvp->pendingPayload($p))]);
    }

    private function fightResult(Request $request, array $r): JsonResponse
    {
        if (isset($r['pending'])) {
            return $this->result($request, ['pending' => $r['pending']]);
        }
        $log = new \App\Game\BattleLog;
        foreach ($r['log'] as $e) {
            $log->add($e['type'], $e['message'], $e['data']);
        }

        return $this->result($request, ['outcome' => $r['outcome'], 'defender' => $r['defender'], 'silver' => $r['silver'], 'rating_change' => $r['rating_change'], 'countered' => $r['countered']], $log);
    }

    /**
     * List recent PvP attack history.
     *
     * Returns your 50 most recent PvP fights as either attacker or defender, including outcomes, silver pillaged, and rating changes.
     */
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
            'countered' => (bool) $l->countered,
        ])]);
    }
}
