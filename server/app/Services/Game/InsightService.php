<?php

namespace App\Services\Game;

use App\Enums\Rarity;
use App\Game\Balance;
use App\Game\Stats;
use App\Models\BotTurn;
use App\Models\Character;
use App\Models\EconomySnapshot;
use App\Models\Item;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Numbers for the admin insight pages: crate odds, economy, levelling and
 * bot activity. Read-only, except snapshot() (hourly) and prune().
 */
class InsightService
{
    /** Below this p-value a spread is flagged as worth a look. */
    public const FLAG_P = 0.01;

    public function __construct(private readonly CrateService $crates) {}

    // ------------------------------------------------------------------
    // Crates
    // ------------------------------------------------------------------

    /**
     * Actual pulls against the configured odds, per crate: by rarity, and
     * by item within each rarity (every item in a rarity is equally likely).
     *
     * @param  int  $days  0 = all time
     * @param  string  $who  all | humans | bots
     */
    public function crates(int $days, string $who): array
    {
        $out = [];
        foreach (config('game.crate_tiers') as $tier => $def) {
            $crate = Item::byKey($def['key']);
            if (! $crate) {
                continue;
            }
            $q = fn () => $this->who(DB::table('crate_openings as o')->where('o.crate_item_id', $crate->id), 'o.character_id', $who)
                ->when($days > 0, fn ($q) => $q->where('o.created_at', '>=', now()->subDays($days)));
            $byRarity = $q()->groupBy('o.rarity')->selectRaw('o.rarity, count(*) n')->pluck('n', 'rarity')->map(fn ($n) => (int) $n);
            $total = $byRarity->sum();
            $rarities = [];
            foreach ([2, 3, 4, 5, 6] as $r) {
                $p = $def['odds'][$r] / 100;
                $n = $byRarity[$r] ?? 0;
                $pool = $this->crates->pool($tier, $r);
                $counts = $q()->where('o.rarity', $r)->groupBy('o.item_id')->selectRaw('o.item_id, count(*) n')->pluck('n', 'item_id');
                [$chi, $df, $pItems] = Stats::chiSquare($pool->map(fn ($i) => (int) ($counts[$i->id] ?? 0))->all(), $pool->map(fn () => $n / max(1, $pool->count()))->all());
                $rarities[] = [
                    'rarity' => $r,
                    'rarity_name' => Rarity::from($r)->label(),
                    'expected_pct' => $def['odds'][$r],
                    'count' => $n,
                    'actual_pct' => $total ? round(100 * $n / $total, 2) : null,
                    'expected_count' => round($total * $p, 1),
                    // How many standard deviations from the expected count (binomial).
                    'z' => $total ? round(($n - $total * $p) / max(1e-9, sqrt($total * $p * (1 - $p))), 2) : null,
                    'items' => $pool->map(fn ($i) => ['name' => $i->name, 'count' => (int) ($counts[$i->id] ?? 0)])->values(),
                    'items_p' => $n ? round($pItems, 4) : null,
                    'items_flag' => $n >= 10 && $pItems < self::FLAG_P,
                ];
            }
            [$chi, $df, $pRarity] = Stats::chiSquare(
                array_map(fn ($x) => $x['count'], $rarities),
                array_map(fn ($x) => $total * $x['expected_pct'] / 100, $rarities),
            );
            $out[] = [
                'tier' => $tier, 'crate' => $crate->name, 'openings' => $total,
                'rarities' => $rarities,
                'chi2' => round($chi, 2), 'df' => $df, 'p' => $total ? round($pRarity, 4) : null,
                'flag' => $total >= 30 && $pRarity < self::FLAG_P,
            ];
        }

        return [
            'days' => $days, 'who' => $who, 'flag_p' => self::FLAG_P, 'pity_threshold' => config('game.pity_threshold'),
            'crates' => $out,
            'recent_big' => $this->who(DB::table('crate_openings as o'), 'o.character_id', $who)
                ->join('items as i', 'i.id', '=', 'o.item_id')->join('items as c', 'c.id', '=', 'o.crate_item_id')
                ->join('characters as ch', 'ch.id', '=', 'o.character_id')->join('users as u', 'u.id', '=', 'ch.user_id')
                ->where('o.rarity', '>=', 5)->latest('o.id')->limit(25)
                ->get(['o.created_at as at', 'u.name', 'u.is_bot', 'i.name as item', 'o.rarity', 'c.name as crate'])
                ->map(fn ($r) => ['at' => Carbon::parse($r->at)->toIso8601String(), 'name' => $r->name, 'is_bot' => (bool) $r->is_bot, 'item' => $r->item, 'rarity' => (int) $r->rarity, 'crate' => $r->crate]),
        ];
    }

    // ------------------------------------------------------------------
    // Economy
    // ------------------------------------------------------------------

    public function economy(): array
    {
        $groups = $this->characters()->groupBy('u.is_bot')
            ->selectRaw('u.is_bot, count(*) n, sum(c.silver) silver, sum(c.gold) gold, sum(c.dust) dust, avg(c.level) lvl')->get()->keyBy(fn ($r) => $r->is_bot ? 'bots' : 'humans');
        $side = fn ($g) => ['players' => (int) ($g->n ?? 0), 'silver' => (int) ($g->silver ?? 0), 'gold' => (int) ($g->gold ?? 0), 'dust' => (int) ($g->dust ?? 0), 'avg_level' => round((float) ($g->lvl ?? 0), 1)];
        $humanSilver = $this->characters()->where('u.is_bot', false)->orderBy('c.silver')->pluck('c.silver')->map(fn ($s) => (int) $s)->values();
        $day = now()->subDay();
        $fills = DB::table('exchange_fills')->where('created_at', '>=', $day);

        return [
            'now' => ['humans' => $side($groups['humans'] ?? null), 'bots' => $side($groups['bots'] ?? null)],
            'human_silver' => [
                'median' => $humanSilver->isEmpty() ? 0 : $humanSilver[intdiv($humanSilver->count(), 2)],
                'top_share_pct' => $humanSilver->sum() ? round(100 * $humanSilver->sortDesc()->take(max(1, (int) ceil($humanSilver->count() / 10)))->sum() / $humanSilver->sum(), 1) : 0,
            ],
            'richest' => $this->characters()->where('u.is_bot', false)->orderByDesc('c.silver')->limit(10)->get(['u.name', 'c.level', 'c.silver', 'c.gold', 'c.dust'])
                ->map(fn ($r) => ['name' => $r->name, 'level' => (int) $r->level, 'silver' => (int) $r->silver, 'gold' => (int) $r->gold, 'dust' => (int) $r->dust]),
            'history' => EconomySnapshot::where('taken_at', '>=', now()->subDays(14))->orderBy('taken_at')->get()->map(fn ($s) => [
                'at' => $s->taken_at->toIso8601String(), 'silver_humans' => (int) $s->silver_humans, 'silver_bots' => (int) $s->silver_bots,
                'gold_humans' => (int) $s->gold_humans, 'gold_bots' => (int) $s->gold_bots, 'gold_price' => $s->gold_price,
                'avg_level_humans' => (float) $s->avg_level_humans, 'avg_level_bots' => (float) $s->avg_level_bots,
            ]),
            'exchange' => [
                'last_price' => DB::table('exchange_fills')->latest('id')->value('price'),
                'fills_24h' => (clone $fills)->count(),
                'gold_24h' => (int) (clone $fills)->sum('quantity'),
                'avg_price_24h' => (int) round((float) (clone $fills)->selectRaw('sum(price * quantity) / nullif(sum(quantity), 0) p')->value('p')),
                'fees_24h' => (int) (clone $fills)->sum('fee'),
                'best_bid' => DB::table('exchange_orders')->where('status', 'open')->where('side', 'buy')->max('price'),
                'best_ask' => DB::table('exchange_orders')->where('status', 'open')->where('side', 'sell')->min('price'),
                'daily' => DB::table('exchange_fills')->where('created_at', '>=', now()->subDays(14))
                    ->selectRaw('date(created_at) d, count(*) fills, sum(quantity) gold, round(sum(price * quantity) / sum(quantity)) price')->groupBy('d')->orderBy('d')->get()
                    ->map(fn ($r) => ['day' => (string) $r->d, 'fills' => (int) $r->fills, 'gold' => (int) $r->gold, 'price' => (int) $r->price]),
            ],
            'auctions' => [
                'open' => DB::table('auctions')->where('status', 'open')->count(),
                'sold_24h' => DB::table('auctions')->where('status', 'sold')->where('closed_at', '>=', $day)->count(),
                'silver_24h' => (int) DB::table('auctions')->where('status', 'sold')->where('closed_at', '>=', $day)->sum('current_bid'),
                'expired_24h' => DB::table('auctions')->where('status', 'expired')->where('closed_at', '>=', $day)->count(),
            ],
            'pvp_24h' => [
                'fights' => DB::table('attack_logs')->where('created_at', '>=', $day)->count(),
                'silver_moved' => (int) DB::table('attack_logs')->where('created_at', '>=', $day)->sum('silver'),
            ],
            'gold_bought_30d' => DB::table('gold_orders')->where('status', 'paid')->where('paid_at', '>=', now()->subDays(30))
                ->selectRaw('count(*) orders, coalesce(sum(gold), 0) gold, coalesce(sum(amount), 0) amount')->first(),
        ];
    }

    // ------------------------------------------------------------------
    // Levelling
    // ------------------------------------------------------------------

    public function levelling(): array
    {
        $today = now()->utc()->toDateString();
        $weekAgo = now()->utc()->subDays(6)->toDateString();
        $xp = fn (string $from) => DB::table('daily_stats')->where('day', '>=', $from)->groupBy('character_id')->selectRaw('character_id, sum(xp) xp')->pluck('xp', 'character_id');
        [$xpToday, $xpWeek] = [$xp($today), $xp($weekAgo)];
        $players = $this->characters()->where('u.is_bot', false)->orderByDesc('c.level')->orderByDesc('c.exp')
            ->get(['c.id', 'u.name', 'c.level', 'c.exp', 'c.energy', 'c.max_energy', 'c.rating', 'c.last_seen_at'])
            ->map(function ($r) use ($xpToday, $xpWeek) {
                $need = Balance::xpForLevel((int) $r->level);
                $perDay = ((int) ($xpWeek[$r->id] ?? 0)) / 7;

                return [
                    'name' => $r->name, 'level' => (int) $r->level, 'exp' => (int) $r->exp, 'next' => $need,
                    'xp_today' => (int) ($xpToday[$r->id] ?? 0), 'xp_7d' => (int) ($xpWeek[$r->id] ?? 0),
                    'days_to_level' => $perDay > 0 ? round(max(0, $need - $r->exp) / $perDay, 1) : null,
                    'energy' => (int) $r->energy, 'max_energy' => (int) $r->max_energy, 'rating' => (int) $r->rating,
                    'last_seen' => $r->last_seen_at ? Carbon::parse($r->last_seen_at)->toIso8601String() : null,
                ];
            });

        return [
            'players' => $players,
            'levels' => $this->characters()->groupBy('c.level', 'u.is_bot')->selectRaw('c.level, u.is_bot, count(*) n')->orderBy('c.level')->get()
                ->groupBy('level')->map(fn ($g, $lvl) => [
                    'level' => (int) $lvl,
                    'humans' => (int) $g->filter(fn ($r) => ! $r->is_bot)->sum('n'),
                    'bots' => (int) $g->filter(fn ($r) => (bool) $r->is_bot)->sum('n'),
                ])->values(),
            'daily' => DB::table('daily_stats as d')->join('characters as c', 'c.id', '=', 'd.character_id')->join('users as u', 'u.id', '=', 'c.user_id')
                ->where('d.day', '>=', now()->utc()->subDays(13)->toDateString())->groupBy('d.day')->orderBy('d.day')
                ->selectRaw('d.day, sum(case when u.is_bot then 0 else d.xp end) humans, sum(case when u.is_bot then d.xp else 0 end) bots')->get()
                ->map(fn ($r) => ['day' => (string) $r->day, 'humans' => (int) $r->humans, 'bots' => (int) $r->bots]),
            'curve' => collect([1, 5, 10, 20, 30, 40, 50, 60, 80, 100])->filter(fn ($l) => $l <= config('game.level_cap'))
                ->map(fn ($l) => ['level' => $l, 'xp' => Balance::xpForLevel($l)])->values(),
        ];
    }

    // ------------------------------------------------------------------
    // Bots
    // ------------------------------------------------------------------

    public function bots(int $hours = 24): array
    {
        $since = now()->subHours($hours);
        $turns = BotTurn::where('created_at', '>=', $since)->get(['actions', 'skipped', 'created_at']);
        $actions = [];
        $skipped = [];
        foreach ($turns as $t) {
            foreach ($t->actions ?? [] as $a) {
                preg_match('/^(.*?)(?: ×(\d+))?$/u', $a, $m);
                $actions[$m[1]] = ($actions[$m[1]] ?? 0) + (int) ($m[2] ?? 1);
            }
            foreach ($t->skipped ?? [] as $s) {
                $skipped[$s] = ($skipped[$s] ?? 0) + 1;
            }
        }
        arsort($actions);
        arsort($skipped);
        $botIds = fn () => $this->characters()->where('u.is_bot', true)->select('c.id');
        $pvp = fn () => DB::table('attack_logs')->where('created_at', '>=', $since);

        return [
            'hours' => $hours,
            'bots' => $this->characters()->where('u.is_bot', true)->selectRaw('count(*) n, min(c.level) lo, max(c.level) hi, sum(c.silver) silver, sum(c.gold) gold')->first(),
            'turns' => $turns->count(),
            'idle_turns' => $turns->filter(fn ($t) => empty($t->actions))->count(),
            'actions' => collect($actions)->map(fn ($n, $a) => ['action' => $a, 'count' => $n])->values(),
            'skipped' => collect($skipped)->take(15)->map(fn ($n, $s) => ['reason' => $s, 'count' => $n])->values(),
            'hourly' => $turns->groupBy(fn ($t) => $t->created_at->copy()->startOfHour()->toIso8601String())->map->count()->sortKeys(),
            'pvp' => [
                'bots_on_humans' => $pvp()->whereIn('attacker_id', $botIds())->whereNotIn('defender_id', $botIds())->count(),
                'bots_on_humans_won' => $pvp()->whereIn('attacker_id', $botIds())->whereNotIn('defender_id', $botIds())->whereColumn('winner_id', 'attacker_id')->count(),
                'humans_on_bots' => $pvp()->whereNotIn('attacker_id', $botIds())->whereIn('defender_id', $botIds())->count(),
                'humans_on_bots_won' => $pvp()->whereNotIn('attacker_id', $botIds())->whereIn('defender_id', $botIds())->whereColumn('winner_id', 'attacker_id')->count(),
                'bots_on_bots' => $pvp()->whereIn('attacker_id', $botIds())->whereIn('defender_id', $botIds())->count(),
            ],
            'helped_humans' => DB::table('encounter_fighters as f')->join('encounters as e', 'e.id', '=', 'f.encounter_id')->where('f.created_at', '>=', $since)
                ->whereIn('f.character_id', $botIds())->whereNotIn('e.finder_id', $botIds())->count(),
            'recent' => BotTurn::with('character.user:id,name')->latest('id')->limit(25)->get()->map(fn ($t) => [
                'at' => $t->created_at->toIso8601String(), 'name' => $t->character?->name(), 'level' => $t->character?->level,
                'actions' => $t->actions, 'skipped' => $t->skipped ?? [],
            ]),
        ];
    }

    // ------------------------------------------------------------------
    // Recording
    // ------------------------------------------------------------------

    /** Hourly: money supply and average levels, for the trend charts. */
    public function snapshot(): EconomySnapshot
    {
        $g = $this->characters()->groupBy('u.is_bot')->selectRaw('u.is_bot, count(*) n, sum(c.silver) silver, sum(c.gold) gold, sum(c.dust) dust, avg(c.level) lvl')->get()->keyBy(fn ($r) => $r->is_bot ? 'b' : 'h');
        $v = fn (string $side, string $col) => $g[$side]->$col ?? 0;

        return EconomySnapshot::create([
            'taken_at' => now(),
            'humans' => (int) $v('h', 'n'), 'bots' => (int) $v('b', 'n'),
            'silver_humans' => (int) $v('h', 'silver'), 'silver_bots' => (int) $v('b', 'silver'),
            'gold_humans' => (int) $v('h', 'gold'), 'gold_bots' => (int) $v('b', 'gold'),
            'dust_humans' => (int) $v('h', 'dust'), 'dust_bots' => (int) $v('b', 'dust'),
            'avg_level_humans' => round((float) $v('h', 'lvl'), 2), 'avg_level_bots' => round((float) $v('b', 'lvl'), 2),
            'gold_price' => DB::table('exchange_fills')->latest('id')->value('price'),
        ]);
    }

    /** Daily: bot turns are kept a week, snapshots 90 days. */
    public function prune(): void
    {
        BotTurn::where('created_at', '<', now()->subDays(7))->delete();
        EconomySnapshot::where('taken_at', '<', now()->subDays(90))->delete();
    }

    /** Every character with its user, except the Discord bot's service account. */
    private function characters(): Builder
    {
        return DB::table('characters as c')->join('users as u', 'u.id', '=', 'c.user_id')->where('u.name', '<>', 'discord-bot');
    }

    private function who(Builder $q, string $col, string $who): Builder
    {
        if ($who === 'all') {
            return $q;
        }
        $bots = Character::whereHas('user', fn ($u) => $u->where('is_bot', true))->select('id');

        return $who === 'bots' ? $q->whereIn($col, $bots) : $q->whereNotIn($col, $bots);
    }
}
