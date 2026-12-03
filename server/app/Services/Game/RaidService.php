<?php

namespace App\Services\Game;

use App\Game\Mention;
use App\Events\RaidAnnounced;
use App\Events\RaidUpdated;
use App\Game\Balance;
use App\Game\BattleLog;
use App\Game\GameException;
use App\Models\Character;
use App\Models\Enemy;
use App\Models\Item;
use App\Models\Raid;
use App\Models\RaidParticipant;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * World boss (always around) and scheduled raid events (config game.raids).
 */
class RaidService
{
    public function __construct(
        private readonly Balance $balance,
        private readonly CharacterService $characters,
        private readonly InventoryService $inventory,
        private readonly ChatService $chat,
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
        $avg = max(10, (int) round((clone $active)->avg('level') ?? 10));
        $boss = Enemy::where('is_boss', true)->where('level', '<=', $avg + 10)->orderByDesc('level')->inRandomOrder()->first()
            ?? Enemy::where('is_boss', true)->orderBy('level')->first();
        if (! $boss) {
            return null;
        }
        $players = max(5, Character::whereHas('user', fn ($q) => $q->where('is_bot', false))->where('last_seen_at', '>', now()->subDays(7))->count());
        $hp = $boss->hp * max(3, min(40, $players));

        $raid = Raid::create(['status' => 'active', 'kind' => 'world', 'enemy_id' => $boss->id, 'max_hp' => $hp, 'hp' => $hp, 'starts_at' => now(), 'ends_at' => now()->addDays(config('game.raids.world.days'))]);
        $this->chat->system("🌍 A world boss has appeared: {$boss->name} (Lv {$boss->level}). It stays for ".config('game.raids.world.days').' days, or until it falls.', links: [Mention::enemy($boss)]);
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
            $this->chat->system("💨 {$r->label()}: {$r->enemy->name} escaped before it could be killed.", links: [Mention::enemy($r->enemy)]);
            event(RaidUpdated::from($r->refresh()));
            event(RaidAnnounced::of('escaped', $r));
        }
        $now = CarbonImmutable::now();
        foreach ($this->slots($now, $now) as $s) {
            if ($s['start']->lte($now) && $now->lt($s['end'])) {
                $this->spawnEvent($s['kind'], $s['start'], $s['end']);
            }
        }
    }

    public function activeEvents(): Collection
    {
        return Raid::where('kind', '<>', 'world')->where('status', 'active')->where('ends_at', '>', now())->orderBy('ends_at')->get();
    }

    public function lastEvent(): ?Raid
    {
        return Raid::where('kind', '<>', 'world')->where('status', '<>', 'active')->latest('scheduled_for')->first();
    }

    public function spawnEvent(string $kind, CarbonImmutable $start, CarbonImmutable $end): ?Raid
    {
        if ($existing = Raid::where('kind', $kind)->where('scheduled_for', $start)->first()) {
            return $existing;
        }
        $ev = config("game.raids.events.$kind");
        $raiders = Character::whereHas('user', fn ($q) => $q->where('is_bot', false))->where('last_seen_at', '>', now()->subDays(7))->orderByDesc('last_seen_at')->limit(25)->get();
        if ($raiders->isEmpty()) {
            $raiders = Character::orderByDesc('level')->limit(25)->get();
        }
        $avg = $raiders->isEmpty() ? 10 : (int) round($raiders->avg('level'));
        $boss = Enemy::where('is_boss', true)->where('level', '<=', max(5, $avg + $ev['level_up']))->orderByDesc('level')->inRandomOrder()->first()
            ?? Enemy::where('is_boss', true)->orderBy('level')->first();
        if (! $boss) {
            return null;
        }
        $strike = $this->estimateStrike($boss, $raiders);
        // Sized from expected damage, so it takes about $ev['raiders'] typical players.
        $hp = max(500, (int) round($strike * $ev['strikes'] * $ev['raiders']));
        try {
            $raid = Raid::create(['status' => 'active', 'kind' => $kind, 'scheduled_for' => $start, 'enemy_id' => $boss->id, 'max_hp' => $hp, 'hp' => $hp, 'starts_at' => $start, 'ends_at' => $end]);
        } catch (QueryException) {
            return Raid::where('kind', $kind)->where('scheduled_for', $start)->first(); // another process won the race
        }
        $this->chat->system("⚔ {$ev['label']} has begun: {$boss->name} (Lv {$boss->level}) has appeared! You have {$ev['minutes']} minutes to bring it down.", links: [Mention::enemy($boss)]);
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
            for ($i = 0; $i < 3; $i++) {
                $hit = $this->balance->rollDamage($me, $foe, 1.5);
                $total += $hit->damage;
                $log->add('player_hit', "You strike the {$boss->name} for {$hit->damage}".($hit->crit ? ' (critical!)' : '').'.', ['damage' => $hit->damage, 'crit' => $hit->crit]);
            }
            $back = $this->balance->rollDamage($foe, $me, 0.8);
            $c->hp = max(0, $c->hp - max(0, $back->damage - $boon['hp'])); // the boon's health takes the blow first
            $c->energy -= config('game.energy.raid');
            $c->last_seen_at = now();
            $c->save();
            // Thorns throw part of its blow back, and count toward your damage.
            $thorns = Balance::thorns($me, $back);
            $total += $thorns;
            $log->add('enemy_hit', ($back->dodged ? "The {$boss->name} lashes out and you dodge." : "The {$boss->name} lashes back for {$back->damage}.").($thorns ? " Your thorns hit back for {$thorns}." : ''), ['taken' => $back->damage, 'thorns' => $thorns]);

            $p = RaidParticipant::where('raid_id', $r->id)->where('character_id', $c->id)->first();
            if ($p) {
                RaidParticipant::where('raid_id', $r->id)->where('character_id', $c->id)->update(['damage' => $p->damage + $total, 'hits' => $p->hits + 1, 'updated_at' => now()]);
            } else {
                RaidParticipant::create(['raid_id' => $r->id, 'character_id' => $c->id, 'damage' => $total, 'hits' => 1]);
            }
            $r->hp = max(0, $r->hp - $total);
            $r->save();
            $log->add('summary', 'Total damage this strike: '.number_format($total).'. Boss HP remaining: '.number_format($r->hp).'.', ['damage' => $total, 'boss_hp' => $r->hp]);
            if ($r->hp <= 0) {
                $this->finish($r, $log);
            }

            return ['raid' => $r, 'damage' => $total, 'log' => $log];
        });
        event(RaidUpdated::from($result['raid']));

        return $result;
    }

    /** Pays out a slain boss. Call inside a transaction holding the raid lock. */
    private function finish(Raid $r, BattleLog $log): void
    {
        $r->update(['status' => 'slain', 'ended_at' => now()]);
        $boss = $r->enemy;
        $mult = (float) config("game.raids.events.{$r->kind}.rewards", 1);
        $weekly = $r->kind === 'weekly';
        $rows = RaidParticipant::where('raid_id', $r->id)->orderByDesc('damage')->get();
        $totalDmg = max(1, (int) $rows->sum('damage'));
        $pot = 400 * $boss->level * $rows->count() * $mult;
        $ids = [
            'gilded' => Item::idByKey('crate_gilded'), 'void' => Item::idByKey('crate_void'), 'key' => Item::idByKey('key_cache'),
            'tier' => Item::idByKey(config('game.crate_tiers.'.Balance::crateTierForLevel($boss->level).'.key')),
        ];
        $chars = Character::whereIn('id', $rows->pluck('character_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $names = Item::whereIn('id', array_values($ids))->pluck('name', 'id');
        $loot = [];
        foreach ($rows->values() as $i => $row) {
            $rank = $i + 1;
            $c = $chars[$row->character_id] ?? null;
            if (! $c) {
                continue;
            }
            $silver = (int) round($pot * $row->damage / $totalDmg + 100 * $boss->level * $mult);
            $xp = (int) round(($boss->xp() * $row->damage / $totalDmg + 20 * $boss->level) * $mult);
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
            $loot[] = [
                'rank' => $rank, 'name' => $c->name(), 'damage' => (int) $row->damage, 'silver' => $silver, 'xp' => $xp,
                'items' => collect($got)->map(fn ($n, $id) => ['name' => $names[$id] ?? '?', 'quantity' => $n])->values()->all(),
            ];
        }
        event(RaidAnnounced::of('slain', $r, $loot));
        $log->add('slain', "The {$boss->name} has been slain! Rewards have been handed out to every raider.");
        if ($r->isEvent()) {
            $topChar = $rows->first() ? ($chars[$rows->first()->character_id] ?? null) : null;
            $top = $topChar?->name() ?? '';
            $this->chat->system("🏆 {$r->label()}: {$boss->name} has been slain by {$rows->count()} ".($rows->count() === 1 ? 'raider' : 'raiders').($top !== '' ? ". Top damage: $top." : '.'),
                links: array_filter([Mention::enemy($boss), $topChar ? Mention::player($topChar) : null]));
        }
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

    /** Starts a raid event of $kind now, lasting $minutes (default: the event's usual length). */
    public function startEvent(string $kind, ?int $minutes = null): Raid
    {
        $ev = config("game.raids.events.$kind") ?? throw new GameException('Unknown raid event.');
        if (Raid::where('kind', $kind)->where('status', 'active')->exists()) {
            throw new GameException("A {$ev['label']} is already running.");
        }
        $start = CarbonImmutable::now()->startOfMinute();
        $raid = $this->spawnEvent($kind, $start, $start->addMinutes($minutes ?? $ev['minutes']));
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
        $this->chat->system("💨 {$r->label()}: {$r->enemy->name} escaped before it could be killed.", links: [Mention::enemy($r->enemy)]);
        event(RaidUpdated::from($r->refresh()));
        event(RaidAnnounced::of('escaped', $r));

        return $r;
    }

    public function leaderboard(Raid $r, int $limit = 10): Collection
    {
        return RaidParticipant::with('character.user')->where('raid_id', $r->id)->orderByDesc('damage')->limit($limit)->get();
    }
}
