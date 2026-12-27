<?php

namespace App\Services\Game;

use App\Events\PlayerNotice;
use App\Events\RaidAnnounced;
use App\Events\RaidStruck;
use App\Events\RaidUpdated;
use App\Game\Balance;
use App\Game\BattleLog;
use App\Game\GameException;
use App\Game\Mention;
use App\Http\Resources\ItemResource;
use App\Models\Character;
use App\Models\Enemy;
use App\Models\Item;
use App\Models\LootDrop;
use App\Models\Raid;
use App\Models\RaidParticipant;
use App\Models\RaidStrike;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * World boss (always around) and scheduled raid events (config game.raids):
 * one raid per tier with players, each a run of bosses fought in turn.
 */
class RaidService
{
    public function __construct(
        private readonly Balance $balance,
        private readonly CharacterService $characters,
        private readonly InventoryService $inventory,
        private readonly ChatService $chat,
        private readonly GuildService $guilds,
    ) {}

    // ------------------------------------------------------------------
    // World boss
    // ------------------------------------------------------------------

    public function world(): ?Raid
    {
        $r = Raid::where('kind', 'world')->where('status', 'active')->latest('id')->first();
        if ($r) {
            if ($r->ends_at->isPast()) {
                $r->update(['status' => 'expired', 'ended_at' => $r->ends_at]);
                event(RaidAnnounced::of('escaped', $r));

                return $this->spawnWorld();
            }

            return $r;
        }
        $last = Raid::where('kind', 'world')->latest('id')->first();
        if ($last && ($last->ended_at ?? $last->ends_at)->gt(now()->subMinutes(config('game.raids.world.cooldown_minutes')))) {
            return null;
        }

        return $this->spawnWorld();
    }

    private function spawnWorld(): ?Raid
    {
        $active = Character::whereHas('user', fn ($q) => $q->where('is_bot', false))->where('last_seen_at', '>', now()->subDays(14));
        // Suits a random active player, so every level band gets its turn (and
        // a busy band more often). Players far above it can't strike it.
        $level = (int) ((clone $active)->inRandomOrder()->value('level') ?? 10);
        $world = fn () => Enemy::where('is_boss', true)->whereNull('raid_tier'); // raid bosses stay in their raids
        $boss = $world()->where('level', '<=', $level + 5)->orderByDesc('level')->first()
            ?? $world()->orderBy('level')->first();
        if (! $boss) {
            return null;
        }
        $players = max(5, Character::whereHas('user', fn ($q) => $q->where('is_bot', false))->where('last_seen_at', '>', now()->subDays(7))->count());
        $hp = $boss->hp * max(3, min(40, $players));

        $raid = Raid::create(['status' => 'active', 'kind' => 'world', 'enemy_id' => $boss->id, 'max_hp' => $hp, 'hp' => $hp, 'starts_at' => now(), 'ends_at' => now()->addDays(config('game.raids.world.days'))]);
        $this->chat->system("🌍 A world boss has appeared: {$boss->name} (Lv {$boss->level}), for heroes up to level ".self::worldMaxLevel($raid).'. It stays for '.config('game.raids.world.days').' days, or until it falls.', links: [Mention::enemy($boss)]);
        event(RaidUpdated::from($raid));
        event(RaidAnnounced::of('spawned', $raid));

        return $raid;
    }

    // ------------------------------------------------------------------
    // Scheduled events
    // ------------------------------------------------------------------

    /** Event slots overlapping [$from, $to], soonest first: [kind, start, end] as CarbonImmutable (UTC). */
    public function slots(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $tz = config('game.raids.timezone');
        $slots = [];
        for ($day = $from->subDay()->setTimezone($tz)->startOfDay(); $day->lte($to->setTimezone($tz)->startOfDay()); $day = $day->addDay()) {
            foreach (config('game.raids.events') as $kind => $ev) {
                if ($ev['days'] !== null && ! in_array($day->isoWeekday(), $ev['days'], true)) {
                    continue;
                }
                foreach ($ev['times'] as $hm) {
                    [$h, $m] = array_map('intval', explode(':', $hm));
                    $start = $day->setTime($h, $m)->utc();
                    $end = $start->addMinutes($ev['minutes']);
                    if ($end->gt($from) && $start->lte($to)) {
                        $slots[] = ['kind' => $kind, 'start' => $start, 'end' => $end];
                    }
                }
            }
        }
        usort($slots, fn ($a, $b) => $a['start'] <=> $b['start']);

        return $slots;
    }

    public function nextEvent(): ?array
    {
        $now = CarbonImmutable::now();
        foreach ($this->slots($now, $now->addDays(8)) as $s) {
            if ($s['start']->gt($now)) {
                return $s;
            }
        }

        return null;
    }

    /**
     * Starts events whose slot is running, expires finished ones, and brings
     * the world boss back once its cooldown is over. Safe to call often.
     */
    public function tick(): void
    {
        $this->world();
        $expired = Raid::where('kind', '<>', 'world')->where('status', 'active')->where('ends_at', '<', now())->get();
        foreach ($expired as $r) {
            $r->update(['status' => 'expired', 'ended_at' => $r->ends_at]);
            $this->escaped($r);
        }
        $now = CarbonImmutable::now();
        foreach ($this->slots($now, $now) as $s) {
            if ($s['start']->lte($now) && $now->lt($s['end'])) {
                $this->spawnTiers($s['kind'], $s['start'], $s['end']);
            }
        }
    }

    /** Says a raid ran out of time, and how far the raiders got. */
    private function escaped(Raid $r): void
    {
        $how = $r->isEvent() && $r->stageCount() > 1
            ? " escaped. The raiders brought down {$r->stage} of {$r->stageCount()} bosses."
            : ' escaped before it could be killed.';
        $this->chat->system("💨 {$r->title()}: {$r->enemy->name}{$how}", links: [Mention::enemy($r->enemy)]);
        event(RaidUpdated::from($r->refresh()));
        event(RaidAnnounced::of('escaped', $r));
    }

    // ------------------------------------------------------------------
    // Tiers
    // ------------------------------------------------------------------

    /** The raid tier for a level (config game.raids.tiers). */
    public static function tierFor(int $level): int
    {
        foreach (config('game.raids.tiers') as $t => $cfg) {
            if ($level <= $cfg['max']) {
                return (int) $t;
            }
        }

        return (int) array_key_last(config('game.raids.tiers'));
    }

    /** Real players seen in the last week, by tier: [tier => Collection of characters]. */
    private function activeByTier(): Collection
    {
        return Character::whereHas('user', fn ($q) => $q->where('is_bot', false))->where('last_seen_at', '>', now()->subDays(7))
            ->orderByDesc('last_seen_at')->get()->groupBy(fn (Character $c) => self::tierFor((int) $c->level));
    }

    /** Starts the $kind raid in every tier that has players. */
    public function spawnTiers(string $kind, CarbonImmutable $start, CarbonImmutable $end): Collection
    {
        return $this->activeByTier()->keys()->sort()->values()
            ->map(fn ($t) => $this->spawnEvent($kind, $start, $end, (int) $t))->filter()->values();
    }

    /**
     * The bosses a $kind raid of $tier fights, weakest first: the weekly takes
     * every one of the tier's bosses, a daily raid a random few, never the
     * weekly's final boss.
     */
    public function lineup(string $kind, int $tier): Collection
    {
        $pool = Enemy::where('raid_tier', $tier)->orderBy('level')->orderBy('id')->get();
        if ($kind === 'weekly') {
            return $pool;
        }
        $count = (int) config("game.raids.tiers.$tier.bosses");

        return $pool->slice(0, max(1, $pool->count() - 1))->shuffle()->take($count)->sortBy(fn ($e) => [$e->level, $e->id])->values();
    }

    public function activeEvents(): Collection
    {
        return Raid::where('kind', '<>', 'world')->where('status', 'active')->where('ends_at', '>', now())->orderBy('ends_at')->get();
    }

    public function lastEvent(): ?Raid
    {
        return Raid::where('kind', '<>', 'world')->where('status', '<>', 'active')->latest('scheduled_for')->first();
    }

    public function spawnEvent(string $kind, CarbonImmutable $start, CarbonImmutable $end, int $tier = 1): ?Raid
    {
        if ($existing = Raid::where('kind', $kind)->where('scheduled_for', $start)->where('tier', $tier)->first()) {
            return $existing;
        }
        $ev = config("game.raids.events.$kind");
        $cfg = config("game.raids.tiers.$tier");
        $bosses = $this->lineup($kind, $tier);
        if ($bosses->isEmpty()) {
            return null;
        }
        $raiders = $this->activeByTier()->get($tier, collect())->take(25);
        if ($raiders->isEmpty()) {
            $raiders = Character::whereBetween('level', [$cfg['min'], $cfg['max']])->orderByDesc('level')->limit(25)->get();
        }
        // Each boss a bit tougher than the last and the final one toughest; all
        // together about $ev['strikes'] strikes from each of $ev['raiders'] raiders.
        $n = $bosses->count();
        $weights = $bosses->keys()->map(fn ($i) => (0.7 + 0.6 * $i / max(1, $n - 1)) * ($i === $n - 1 ? 1.3 : 1.0));
        $sum = $weights->sum();
        $stages = $bosses->values()->map(fn (Enemy $b, $i) => [
            'enemy_id' => $b->id,
            'max_hp' => max(300, (int) round($this->estimateStrike($b, $raiders) * $ev['strikes'] * $ev['raiders'] * $weights[$i] / $sum)),
        ])->all();
        $first = $bosses->first();
        try {
            $raid = Raid::create([
                'status' => 'active', 'kind' => $kind, 'tier' => $tier, 'scheduled_for' => $start, 'enemy_id' => $first->id,
                'stage' => 0, 'stages' => $stages, 'max_hp' => $stages[0]['max_hp'], 'hp' => $stages[0]['max_hp'], 'starts_at' => $start, 'ends_at' => $end,
            ]);
        } catch (QueryException) {
            return Raid::where('kind', $kind)->where('scheduled_for', $start)->where('tier', $tier)->first(); // another process won the race
        }
        $minutes = (int) $start->diffInMinutes($end);
        $this->chat->system("⚔ {$raid->title()} has begun: {$n} bosses stand in the way, starting with {$first->name} (Lv {$first->level}). You have {$minutes} minutes to bring them all down.", links: [Mention::enemy($first)]);
        event(RaidUpdated::from($raid));
        event(RaidAnnounced::of('spawned', $raid));

        return $raid;
    }

    /** Median damage of one raid strike (three blows at 150%) by these characters. */
    public function estimateStrike(Enemy $boss, Collection $characters): float
    {
        $foe = $boss->combatant();
        $samples = [];
        foreach ($characters as $c) {
            $me = $c->combatant();
            $sum = 0;
            for ($i = 0; $i < 30; $i++) {
                $sum += $this->balance->rollDamage($me, $foe, 1.5)->damage;
            }
            $samples[] = 3 * $sum / 30;
        }
        if (! $samples) {
            return 6.0 * max(1, $boss->level);
        }
        sort($samples);
        $n = count($samples);

        return $n % 2 ? $samples[intdiv($n, 2)] : ($samples[$n / 2 - 1] + $samples[$n / 2]) / 2;
    }

    // ------------------------------------------------------------------
    // Fighting
    // ------------------------------------------------------------------

    public function strike(Character $character, Raid $raid): array
    {
        $this->tick();
        $result = DB::transaction(function () use ($character, $raid) {
            $r = Raid::lockForUpdate()->findOrFail($raid->id);
            if (! $r->isActive()) {
                throw new GameException($r->isEvent() ? 'That raid is over.' : 'No boss is roaming right now. Check back soon.');
            }
            $c = Character::lockForUpdate()->findOrFail($character->id);
            if ($why = $c->expeditionBlock('raid')) {
                throw new GameException($why);
            }
            $p = RaidParticipant::where('raid_id', $r->id)->where('character_id', $c->id)->first();
            // Each tier raids on its own; anyone who has already struck may see it through.
            if ($r->tier && ! $p && self::tierFor((int) $c->level) !== (int) $r->tier) {
                $t = config("game.raids.tiers.{$r->tier}");
                throw new GameException("This raid is for levels {$t['min']}–{$t['max']}. Look for the one for your level on the Raids page.");
            }
            // Likewise the world boss is left to those it suits.
            if (! $r->isEvent() && ! $p && $c->level > self::worldMaxLevel($r)) {
                throw new GameException("{$r->enemy->name} is for heroes up to level ".self::worldMaxLevel($r).'. Leave it to them; a stronger one will come.');
            }
            $this->characters->regen($c);
            if ($c->energy < config('game.energy.raid')) {
                throw new GameException('You need '.config('game.energy.raid').' energy to strike the boss.');
            }
            if ($c->hp <= 0) {
                throw new GameException('You are unconscious.');
            }
            $boss = $r->enemy;
            $boon = $c->partyBoon();
            $me = $c->huntCombatant($boon);
            $foe = $boss->combatant();
            $log = new BattleLog;
            if (array_sum($boon) > 0) {
                $log->add('info', "Your party lends you strength: +{$boon['atk']} attack, +{$boon['def']} defence, +{$boon['hp']} health.", ['party_boon' => $boon]);
            }
            $total = 0;
            $crits = 0;
            for ($i = 0; $i < 3; $i++) {
                $hit = $this->balance->rollDamage($me, $foe, 1.5);
                $total += $hit->damage;
                $crits += $hit->crit ? 1 : 0;
                $log->add('player_hit', 'You strike '.self::the($boss)." for {$hit->damage}".($hit->crit ? ' (critical!)' : '').'.', ['damage' => $hit->damage, 'crit' => $hit->crit]);
            }
            $back = $this->balance->rollDamage($foe, $me, 0.8);
            $c->hp = max(0, $c->hp - max(0, $back->damage - $boon['hp'])); // the boon's health takes the blow first
            $c->energy -= config('game.energy.raid');
            $c->last_seen_at = now();
            $c->save();
            // Thorns throw part of its blow back, and count toward your damage.
            $thorns = Balance::thorns($me, $back);
            $total += $thorns;
            $log->add('enemy_hit', ($back->dodged ? ucfirst(self::the($boss)).' lashes out and you dodge.' : ucfirst(self::the($boss))." lashes back for {$back->damage}.").($thorns ? " Your thorns hit back for {$thorns}." : ''), ['taken' => $back->damage, 'thorns' => $thorns]);

            if ($p) {
                RaidParticipant::where('raid_id', $r->id)->where('character_id', $c->id)->update(['damage' => $p->damage + $total, 'stage_damage' => $p->stage_damage + $total, 'hits' => $p->hits + 1, 'updated_at' => now()]);
            } else {
                RaidParticipant::create(['raid_id' => $r->id, 'character_id' => $c->id, 'damage' => $total, 'stage_damage' => $total, 'hits' => 1]);
            }
            $r->hp = max(0, $r->hp - $total);
            $r->save();
            $log->add('summary', 'Total damage this strike: '.number_format($total).'. Boss HP remaining: '.number_format($r->hp).'.', ['damage' => $total, 'boss_hp' => $r->hp]);
            $strike = RaidStrike::create([
                'raid_id' => $r->id, 'character_id' => $c->id, 'enemy_id' => $boss->id, 'damage' => $total, 'crits' => $crits,
                'taken' => $back->dodged ? 0 : $back->damage, 'dodged' => $back->dodged, 'felled' => $r->hp <= 0,
            ]);
            if ($r->hp <= 0) {
                if (! $r->isEvent()) {
                    $this->finish($r, $log, $c->id);
                } else {
                    $this->bossDown($r, $log);
                    $r->isLastStage() ? $this->clear($r, $log, $c->id) : $this->advance($r, $log);
                }
            }

            return ['raid' => $r, 'damage' => $total, 'log' => $log, 'strike' => $strike];
        });
        event(new RaidStruck($result['strike']));
        event(RaidUpdated::from($result['raid']));

        return $result;
    }

    /**
     * A raid boss fell: everyone who hit it shares silver and experience by
     * the damage they dealt to it. Call inside the raid's transaction.
     */
    private function bossDown(Raid $r, BattleLog $log): void
    {
        $boss = $r->enemy;
        $mult = (float) config("game.raids.events.{$r->kind}.rewards", 1);
        $rows = RaidParticipant::where('raid_id', $r->id)->where('stage_damage', '>', 0)->get();
        $total = max(1, (int) $rows->sum('stage_damage'));
        $pot = 150 * $boss->level * $rows->count() * $mult;
        $chars = Character::whereIn('id', $rows->pluck('character_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        foreach ($rows as $row) {
            if (! $c = $chars[$row->character_id] ?? null) {
                continue;
            }
            $share = $row->stage_damage / $total;
            $silver = (int) round($pot * $share + 40 * $boss->level * $mult);
            $xp = (int) round(($boss->xp() * $share + 8 * $boss->level) * $mult);
            $silver -= $this->guilds->tax($c, $silver);
            $c->silver += $silver;
            $this->characters->addExp($c, $xp);
            $c->save();
            RaidParticipant::where('raid_id', $r->id)->where('character_id', $c->id)->update(['silver' => $row->silver + $silver, 'xp' => $row->xp + $xp, 'stage_damage' => 0]);
        }
        $log->add('slain', ucfirst(self::the($boss)).' has fallen (boss '.($r->stage + 1)." of {$r->stageCount()})! Everyone who struck it shares the spoils.");
    }

    /** What the one who landed the final blow got, for their own log. */
    private function logLoot(BattleLog $log, array $got, $names): void
    {
        $rarity = Item::whereIn('id', array_keys($got))->pluck('rarity', 'id');
        foreach ($got as $id => $n) {
            $log->add('loot', 'You receive '.($names[$id] ?? 'an item').($n > 1 ? " ×$n" : '').'.', ['item_id' => $id, 'rarity' => (int) ($rarity[$id] ?? 0), 'quantity' => $n]);
        }
    }

    /**
     * Tells every raider but the one who landed the final blow (their own log
     * shows it) how the fight ended and what they took home: a private chat
     * notice, and a live one once the raid's transaction commits.
     *
     * @param  array<int, array{rank: int, damage: int, silver: int, xp: int, loot: array<int, int>}>  $results  by character id
     */
    private function tellRaiders(Raid $r, string $headline, Collection $chars, array $results, ?int $striker): void
    {
        $boss = $r->enemy;
        $by = $striker ? ($chars[$striker] ?? null)?->name() : null;
        $items = Item::whereIn('id', collect($results)->flatMap(fn ($x) => array_keys($x['loot']))->unique()->values())->get()->keyBy('id');
        foreach ($results as $id => $x) {
            $c = $chars[$id] ?? null;
            if ($id === $striker || ! $c?->user || $c->user->is_bot) {
                continue;
            }
            $got = collect($x['loot'])->keys()->map(fn ($i) => $items[$i] ?? null)->filter()->values();
            $list = $got->map(fn (Item $i) => $i->name.($x['loot'][$i->id] > 1 ? ' ×'.$x['loot'][$i->id] : ''))->implode(', ');
            $this->chat->notify($c->user, "🏆 {$headline}".($by ? " by {$by}'s blow" : '').'! You placed #'.$x['rank'].' with '.number_format($x['damage']).' damage and earned '
                .number_format($x['silver']).' silver and '.number_format($x['xp']).' experience'.($list !== '' ? ", plus {$list}" : '').'.',
                [Mention::enemy($boss), ...($by ? [Mention::player($chars[$striker])] : []), ...$got->map(fn (Item $i) => Mention::item($i))->all()]);
            $notice = new PlayerNotice($c->user, 'raid.won', [
                'raid_id' => $r->id, 'kind' => $r->kind, 'headline' => $headline, 'boss' => $boss->name, 'by' => $by,
                'rank' => $x['rank'], 'damage' => $x['damage'], 'silver' => $x['silver'], 'xp' => $x['xp'],
                'items' => ItemResource::collection($got)->resolve(), 'counts' => (object) $x['loot'],
            ]);
            DB::afterCommit(fn () => event($notice));
        }
    }

    /** On to the next boss. */
    private function advance(Raid $r, BattleLog $log): void
    {
        $was = $r->enemy;
        $r->stage++;
        $next = $r->stages[$r->stage];
        $r->enemy_id = $next['enemy_id'];
        $r->hp = $r->max_hp = $next['max_hp'];
        $r->save();
        $r->load('enemy');
        $boss = $r->enemy;
        $left = $r->stageCount() - $r->stage;
        $log->add('info', "{$boss->name} (Lv {$boss->level}) steps forward. ".($left === 1 ? 'The final boss!' : "$left bosses left."));
        $this->chat->system("⚔ {$r->title()}: {$was->name} has fallen! {$boss->name} steps forward".($left === 1 ? ', the final boss.' : " ($left bosses left)."), links: [Mention::enemy($was), Mention::enemy($boss)]);
    }

    /**
     * Every boss is down: crates and keys by rank, and a tier Epic for everyone
     * who did their share, with a small chance of a Legendary instead (on a
     * weekly clear also the weekly-only ones). Bots get the crates only.
     */
    private function clear(Raid $r, BattleLog $log, ?int $striker = null): void
    {
        $r->update(['status' => 'slain', 'ended_at' => now()]);
        $weekly = $r->kind === 'weekly';
        $rows = RaidParticipant::where('raid_id', $r->id)->orderByDesc('damage')->get();
        $total = max(1, (int) $rows->sum('damage'));
        $chars = Character::with('user')->whereIn('id', $rows->pluck('character_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $tierLevel = (int) config("game.raids.tiers.{$r->tier}.max");
        $ids = [
            'gilded' => Item::idByKey('crate_gilded'), 'void' => Item::idByKey('crate_void'), 'key' => Item::idByKey('key_cache'),
            'tier' => Item::idByKey(config('game.crate_tiers.'.Balance::crateTierForLevel($tierLevel).'.key')),
        ];
        $gear = Item::where('raid_tier', $r->tier)->get();
        // Raid gear is Epic, or rarer than Rare only from the tier where Epics exist (config game.rarity_min_level).
        $epics = $gear->where('source', 'raid')->where('rarity', '<', 5)->values();
        $legendaries = $gear->where('source', 'raid')->where('rarity', 5)->values();
        $uniques = $gear->where('source', 'weekly')->values();
        $minShare = config('game.raids.epic_min_share_pct') / 100;
        $names = Item::whereIn('id', array_values($ids))->pluck('name', 'id');
        $loot = [];
        $results = [];
        $finalBoss = $r->enemy;
        foreach ($rows->values() as $i => $row) {
            $rank = $i + 1;
            if (! $c = $chars[$row->character_id] ?? null) {
                continue;
            }
            $got = [];
            $give = function (int $id, int $n = 1) use ($c, &$got) {
                $this->inventory->give($c, $id, $n);
                $got[$id] = ($got[$id] ?? 0) + $n;
            };
            if ($rank === 1) {
                $give($ids['gilded'], $weekly ? 2 : 1);
                $give($ids['key'], $weekly ? 3 : 2);
            } elseif ($rank <= 3) {
                $give($weekly ? $ids['gilded'] : $ids['void']);
                $give($ids['key'], $weekly ? 2 : 1);
            } elseif ($rank <= 10) {
                $give($ids['void']);
                if ($weekly) {
                    $give($ids['key']);
                }
            } else {
                $give($ids['tier']);
                if ($weekly) {
                    $give($ids['key']);
                }
            }
            // Raid gear: for players who pulled their weight (bots never own anything above Rare).
            $prizes = [];
            if (! $c->user?->is_bot && $row->damage / $total >= $minShare && $epics->isNotEmpty()) {
                $pool = $weekly ? $legendaries->concat($uniques) : $legendaries;
                $odds = config($weekly ? 'game.raids.weekly_legendary_per_mille' : 'game.raids.legendary_per_mille') / 1000;
                $prizes[] = $pool->isNotEmpty() && $this->balance->chance($odds) ? $pool->random() : $epics->random();
            }
            foreach ($prizes as $item) {
                $give($item->id);
                $names[$item->id] = $item->name;
                if ($item->rarity >= 5) {
                    LootDrop::create(['character_id' => $c->id, 'enemy_id' => $finalBoss->id, 'item_id' => $item->id, 'rarity' => $item->rarity]);
                    $this->chat->system("🌟 {$c->name()} won {$item->name} from {$r->tierName()}!", links: [Mention::player($c), Mention::item($item)]);
                }
            }
            RaidParticipant::where('raid_id', $r->id)->where('character_id', $c->id)->update(['loot' => json_encode((object) $got)]);
            $results[$c->id] = ['rank' => $rank, 'damage' => (int) $row->damage, 'silver' => (int) $row->silver, 'xp' => (int) $row->xp, 'loot' => $got];
            $loot[] = [
                'rank' => $rank, 'name' => $c->name(), 'damage' => (int) $row->damage, 'silver' => (int) $row->silver, 'xp' => (int) $row->xp,
                'items' => collect($got)->map(fn ($n, $id) => ['name' => $names[$id] ?? '?', 'quantity' => $n])->values()->all(),
            ];
            if ($c->id === $striker) {
                $this->logLoot($log, $got, $names);
            }
        }
        event(RaidAnnounced::of('slain', $r, $loot));
        $this->tellRaiders($r, "{$r->title()} is cleared", $chars, $results, $striker);
        $log->add('slain', "{$r->tierName()} is cleared! Every boss has fallen. Rewards have been handed out to every raider.");
        $topChar = $rows->first() ? ($chars[$rows->first()->character_id] ?? null) : null;
        $this->chat->system("🏆 {$r->title()} is cleared: all {$r->stageCount()} bosses slain by {$rows->count()} ".($rows->count() === 1 ? 'raider' : 'raiders').($topChar ? ". Top damage: {$topChar->name()}." : '.'),
            links: array_filter([Mention::enemy($finalBoss), $topChar ? Mention::player($topChar) : null]));
    }

    /** Pays out a slain world boss. Call inside a transaction holding the raid lock. */
    private function finish(Raid $r, BattleLog $log, ?int $striker = null): void
    {
        $r->update(['status' => 'slain', 'ended_at' => now()]);
        $boss = $r->enemy;
        $mult = 1.0;
        $weekly = false;
        $rows = RaidParticipant::where('raid_id', $r->id)->orderByDesc('damage')->get();
        $totalDmg = max(1, (int) $rows->sum('damage'));
        $pot = 400 * $boss->level * $rows->count() * $mult;
        // Crates by the boss's level: the top raider gets one a tier above its
        // usual crate, the next two its usual one plus a step up for the top.
        $base = Balance::crateTierForLevel($boss->level);
        $crate = fn (int $t) => Item::idByKey(config('game.crate_tiers.'.min(4, $t).'.key'));
        $ids = ['gilded' => $crate($base + 1), 'void' => $crate($base), 'key' => Item::idByKey('key_cache'), 'tier' => $crate($base)];
        $chars = Character::with('user')->whereIn('id', $rows->pluck('character_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $names = Item::whereIn('id', array_values($ids))->pluck('name', 'id');
        $loot = [];
        $results = [];
        foreach ($rows->values() as $i => $row) {
            $rank = $i + 1;
            $c = $chars[$row->character_id] ?? null;
            if (! $c) {
                continue;
            }
            $silver = (int) round($pot * $row->damage / $totalDmg + 100 * $boss->level * $mult);
            $xp = (int) round(($boss->xp() * $row->damage / $totalDmg + 20 * $boss->level) * $mult);
            $silver -= $this->guilds->tax($c, $silver);
            $c->silver += $silver;
            $this->characters->addExp($c, $xp);
            $c->save();
            $got = [];
            $give = function (string $k, int $n = 1) use ($c, $ids, &$got) {
                $this->inventory->give($c, $ids[$k], $n);
                $got[$ids[$k]] = ($got[$ids[$k]] ?? 0) + $n;
            };
            if ($rank === 1) {
                $give('gilded', $weekly ? 2 : 1);
                $give('key', $weekly ? 3 : 2);
            } elseif ($rank <= 3) {
                $give($weekly ? 'gilded' : 'void');
                $give('key', $weekly ? 2 : 1);
            } elseif ($rank <= 10) {
                $give('void');
                if ($weekly) {
                    $give('key');
                }
            } else {
                $give('tier');
                if ($weekly) {
                    $give('key');
                }
            }
            // A piece of gear from near the boss's level.
            if ($item = $this->worldGear($c, $rank, $boss->level)) {
                $this->inventory->give($c, $item->id);
                $got[$item->id] = ($got[$item->id] ?? 0) + 1;
                $names[$item->id] = $item->name;
                app(HuntService::class)->showOff($c, $boss, $item);
            }
            RaidParticipant::where('raid_id', $r->id)->where('character_id', $c->id)
                ->update(['silver' => $row->silver + $silver, 'xp' => $row->xp + $xp, 'loot' => json_encode((object) $got)]);
            $results[$c->id] = ['rank' => $rank, 'damage' => (int) $row->damage, 'silver' => $silver, 'xp' => $xp, 'loot' => $got];
            $loot[] = [
                'rank' => $rank, 'name' => $c->name(), 'damage' => (int) $row->damage, 'silver' => $silver, 'xp' => $xp,
                'items' => collect($got)->map(fn ($n, $id) => ['name' => $names[$id] ?? '?', 'quantity' => $n])->values()->all(),
            ];
            if ($c->id === $striker) {
                $this->logLoot($log, $got, $names);
            }
        }
        event(RaidAnnounced::of('slain', $r, $loot));
        $this->tellRaiders($r, ucfirst(self::the($boss)).' has been slain', $chars, $results, $striker);
        $log->add('slain', ucfirst(self::the($boss)).' has been slain! Rewards have been handed out to every raider.');
    }

    // ------------------------------------------------------------------
    // Admin triggers
    // ------------------------------------------------------------------

    /** Summons a world boss now, skipping the cooldown. With $replace, the current one leaves first. */
    public function summonWorld(bool $replace = false): Raid
    {
        if ($current = Raid::where('kind', 'world')->where('status', 'active')->latest('id')->first()) {
            if (! $replace) {
                throw new GameException("{$current->enemy->name} is already roaming. Replace it to summon a new world boss.");
            }
            $this->end($current);
        }

        return $this->spawnWorld() ?? throw new GameException('There is no boss creature to summon.');
    }

    /**
     * Starts a raid event of $kind now, lasting $minutes (default: the event's
     * usual length): in $tier, or in every tier with players (tier 1 if none).
     */
    public function startEvent(string $kind, ?int $minutes = null, ?int $tier = null): Raid
    {
        $ev = config("game.raids.events.$kind") ?? throw new GameException('Unknown raid event.');
        if ($tier !== null && ! config("game.raids.tiers.$tier")) {
            throw new GameException('Unknown raid tier.');
        }
        if (Raid::where('kind', $kind)->where('status', 'active')->when($tier, fn ($q) => $q->where('tier', $tier))->exists()) {
            throw new GameException("A {$ev['label']} is already running.");
        }
        $start = CarbonImmutable::now()->startOfMinute();
        $end = $start->addMinutes($minutes ?? $ev['minutes']);
        $raids = $tier !== null ? collect([$this->spawnEvent($kind, $start, $end, $tier)])->filter() : $this->spawnTiers($kind, $start, $end);
        $raid = $raids->first() ?? $this->spawnEvent($kind, $start, $end, 1);
        if (! $raid || $raid->status !== 'active') {
            throw new GameException('That raid could not be started.');
        }

        return $raid;
    }

    /** Sends a live boss away early, as if it escaped (no rewards). */
    public function end(Raid $r): Raid
    {
        if ($r->status !== 'active') {
            throw new GameException('That boss is not active.');
        }
        $r->update(['status' => 'expired', 'ended_at' => now()]);
        $this->escaped($r);

        return $r;
    }

    public function leaderboard(Raid $r, int $limit = 10): Collection
    {
        return RaidParticipant::with('character.user')->where('raid_id', $r->id)->orderByDesc('damage')->limit($limit)->get();
    }

    /** "the Ancient Wyrm", but named bosses ("Gorvak the Bridge Troll") and some already say "The". */
    private static function the(Enemy $boss): string
    {
        return $boss->raid_tier !== null || str_starts_with($boss->name, 'The ') || str_contains($boss->name, ' the ') ? $boss->name : "the {$boss->name}";
    }

    /** The highest level that may join the world boss. */
    public static function worldMaxLevel(Raid $r): int
    {
        return (int) $r->enemy->level + (int) config('game.raids.world.max_over');
    }

    /** The gear a world boss raider of $rank wins: rarity by rank (bots top out at Rare), from near the boss's level. */
    private function worldGear(Character $c, int $rank, int $level): ?Item
    {
        $ladder = config('game.raids.world.gear');
        ksort($ladder);
        $rarity = 1;
        foreach ($ladder as $from => $r) {
            if ($rank >= $from) {
                $rarity = $r;
            }
        }
        if ($this->balance->percent((int) config('game.raids.world.gear_upgrade_pct'))) {
            $rarity++;
        }
        // Never better than Epic for sure: an Epic has a small chance of being a Legendary.
        $rarity = min($rarity, 4);
        if ($rarity === 4 && $this->balance->chance(config('game.raids.legendary_per_mille') / 1000)) {
            $rarity = 5;
        }
        if ($c->user?->is_bot) {
            $rarity = min($rarity, BotService::MAX_RARITY);
        }

        return HuntService::pickDrop($rarity, $level);
    }
}
