<?php

namespace App\Services\Game;

use App\Game\Balance;
use App\Game\BalanceSchema;
use App\Game\BalanceSettings;
use App\Game\Combatant;
use App\Game\SeededRng;
use App\Models\BalanceVersion;
use App\Models\Character;
use App\Models\Enemy;
use App\Models\Item;
use Illuminate\Validation\ValidationException;

/**
 * Runs game rules many times under a set of balance settings, without
 * touching player data, and compares the results between settings.
 *
 * Each scenario returns metrics (label => value) and tables (title =>
 * rows of label => share or count) so two runs can be laid side by side.
 */
class SimulatorService
{
    /** Scenario => most runs per side. */
    public const SCENARIOS = ['hunt' => 20000, 'crates' => 200000, 'workshop' => 50000, 'reforge' => 50000, 'raids' => 200000, 'training' => 1];

    private Balance $b;

    /**
     * Runs $scenario under each of $sides ('default', 'live', 'draft' or a
     * version id), with the same seed so differences come from the settings.
     * With $sweep, runs the first side once per value of one setting instead.
     */
    public function compare(string $scenario, array $params, int $runs, ?int $seed, array $sides, ?array $sweep = null): array
    {
        set_time_limit(180);
        $runs = max(1, min(self::SCENARIOS[$scenario], $runs));
        $seed ??= random_int(1, 2_000_000_000);
        if ($sweep) {
            $base = $this->overrides($sides[0]);
            $field = BalanceSchema::fields()[$sweep['path']] ?? throw ValidationException::withMessages(['sweep.path' => 'Unknown setting.']);
            $key = $sweep['key'] ?? null;
            if ($field['type'] !== 'number' && ($key === null || ! array_key_exists($key, BalanceSettings::values($base)[$sweep['path']]))) {
                throw ValidationException::withMessages(['sweep.key' => 'Choose which entry of this setting to sweep.']);
            }
            $out = [];
            foreach ($sweep['values'] as $v) {
                $ov = $base;
                if ($field['type'] === 'number') {
                    $ov[$sweep['path']] = $v + 0;
                } else {
                    $ov[$sweep['path']] = BalanceSettings::values($base)[$sweep['path']];
                    $ov[$sweep['path']][$key] = $v + 0;
                }
                $out[] = ['label' => $field['label'].($key !== null ? " [$key]" : '').' = '.$v] + $this->runUnder($ov, $scenario, $params, $runs, $seed);
            }

            return ['scenario' => $scenario, 'runs' => $runs, 'seed' => $seed, 'sides' => $out];
        }

        return ['scenario' => $scenario, 'runs' => $runs, 'seed' => $seed, 'sides' => array_map(
            fn ($s) => ['label' => $this->label($s)] + $this->runUnder($this->overrides($s), $scenario, $params, $runs, $seed),
            $sides,
        )];
    }

    private function overrides(string $side): array
    {
        return match ($side) {
            'default' => [],
            'live' => BalanceSettings::live()['overrides'],
            'draft' => BalanceVersion::where('status', BalanceVersion::DRAFT)->latest('id')->first()?->overrides
                ?? throw ValidationException::withMessages(['sides' => 'There is no draft to simulate.']),
            default => BalanceVersion::where('status', BalanceVersion::PUBLISHED)->find((int) $side)?->overrides
                ?? throw ValidationException::withMessages(['sides' => "Version $side does not exist."]),
        };
    }

    private function label(string $side): string
    {
        return match ($side) {
            'default' => 'File defaults',
            'live' => 'Live',
            'draft' => 'Draft',
            default => "Version #$side",
        };
    }

    private function runUnder(array $overrides, string $scenario, array $params, int $runs, int $seed): array
    {
        return BalanceSettings::with($overrides, function () use ($scenario, $params, $runs, $seed) {
            $this->b = new Balance(new SeededRng($seed));

            return $this->{$scenario}($params, $runs);
        });
    }

    private static function int(array $p, string $k, int $default, int $min, int $max): int
    {
        return max($min, min($max, (int) ($p[$k] ?? $default)));
    }

    /** Share (%) of $n in $total, to 3 places. */
    private static function pct(float $n, float $total): float
    {
        return $total > 0 ? round($n * 100 / $total, 3) : 0.0;
    }

    private static function rarityRows(array $counts, int $total): array
    {
        $rows = [];
        foreach (BalanceSchema::RARITIES as $r => $name) {
            $rows[$name] = self::pct($counts[$r] ?? 0, $total);
        }

        return $rows;
    }

    private static function spread(array $xs): array
    {
        sort($xs);
        $n = count($xs);

        return [
            'mean' => $n ? round(array_sum($xs) / $n, 2) : 0,
            'median' => $n ? $xs[intdiv($n, 2)] : 0,
            'p90' => $n ? $xs[min($n - 1, (int) floor($n * 0.9))] : 0,
            'max' => $n ? $xs[$n - 1] : 0,
        ];
    }

    /**
     * Solo hunts at a level. The player is a real character (by name) or a
     * stand-in trained to train_pct% of the caps, wearing weapon, shield and
     * armour of gear_rarity at +plus from the best tier for their level (stats
     * from the item stat settings). Creatures use the enemy settings.
     */
    private function hunt(array $p, int $runs): array
    {
        $level = self::int($p, 'level', 20, 1, (int) config('game.level_cap'));
        $me = $this->huntPlayer($p, $level);
        $level = $me->level;
        [$lo, $hi] = Balance::huntLevelWindow($level);
        $pool = Enemy::where('is_boss', false)->whereBetween('level', [$lo, $hi])->get(['level', 'rarity'])->map(fn ($e) => [(int) $e->level, (int) $e->rarity])->all();
        if (! $pool) {
            $near = Enemy::where('is_boss', false)->orderByRaw('ABS(CAST(level AS SIGNED) - ?)', [$level])->first();
            $pool = $near ? [[(int) $near->level, (int) $near->rarity]] : [[$level, 1]];
        }
        $fx = $me->effects;
        $energy = config('game.energy');
        $wins = $losses = $rounds = $silver = $xp = $gold = $crates = $potions = $energyUsed = $items = 0;
        $hpLost = 0.0;
        $foes = $drops = [];
        for ($i = 0; $i < $runs; $i++) {
            $cap = $this->b->rollHuntRarity();
            $choices = array_values(array_filter($pool, fn ($e) => $e[1] <= $cap)) ?: array_values(array_filter($pool, fn ($e) => $e[1] === min(array_column($pool, 1))));
            [$eLevel, $eRarity] = $this->b->rng()->pick($choices);
            $foes[$eRarity] = ($foes[$eRarity] ?? 0) + 1;
            $s = Balance::enemyStats($eLevel, $eRarity);
            $foe = new Combatant('Creature', $eLevel, $s['atk'], $s['def'], $s['hp'], $s['hp']);
            $hero = new Combatant($me->name, $me->level, $me->atk, $me->def, $me->maxHp, $me->maxHp, $fx);
            [$outcome, $r] = $this->battle($hero, $foe);
            $rounds += $r;
            $hpLost += ($hero->maxHp - max(0, $hero->hp)) / max(1, $hero->maxHp);
            $energyUsed += $energy['search'] + ($outcome === 'win' ? $energy['hunt_win'] : $energy['hunt_loss']);
            if ($outcome !== 'win') {
                $losses += $outcome === 'loss' ? 1 : 0;

                continue;
            }
            $wins++;
            $silver += (int) round($this->b->enemySilver($eLevel, $eRarity) * (1 + ($fx['silver_pct'] ?? 0) / 100));
            $xp += (int) round(Balance::enemyXp($eLevel, $eRarity) * (1 + ($fx['xp_pct'] ?? 0) / 100));
            $gold += $this->goldDrop();
            if ($this->b->chance(Balance::lootChance($eRarity, (int) ($fx['loot_pct'] ?? 0)))) {
                for ($n = $this->b->lootCount($eRarity); $n > 0; $n--) {
                    $dr = Balance::capRarity($this->b->rollDropRarity($eRarity), $eLevel);
                    $drops[$dr] = ($drops[$dr] ?? 0) + 1;
                    $items++;
                }
            }
            $potions += $this->b->percent((int) config('game.potion_drop_pct')) ? 1 : 0;
            $crates += $this->b->chance(Balance::crateChance($eRarity, (int) ($fx['crate_pct'] ?? 0))) ? 1 : 0;
        }

        return [
            'metrics' => [
                'Player level' => $level,
                'Player attack / defence / HP' => "{$me->atk} / {$me->def} / {$me->maxHp}",
                'Win rate (%)' => self::pct($wins, $runs),
                'Loss rate (%)' => self::pct($losses, $runs),
                'Draw rate (%)' => self::pct($runs - $wins - $losses, $runs),
                'Average rounds' => round($rounds / $runs, 2),
                'Average HP lost (%)' => round($hpLost * 100 / $runs, 2),
                'Silver per fight' => round($silver / $runs, 1),
                'Experience per fight' => round($xp / $runs, 1),
                'Energy per win' => $wins ? round($energyUsed / $wins, 1) : null,
                'Gear drops per 100 fights' => round($items * 100 / $runs, 2),
                'Crates per 100 fights' => round($crates * 100 / $runs, 3),
                'Potions per 100 fights' => round($potions * 100 / $runs, 2),
                'Gold per 10,000 fights' => round($gold * 10000 / $runs, 2),
                'Fights to level up' => $xp ? (int) ceil(Balance::xpForLevel($level) / ($xp / $runs)) : null,
            ],
            'tables' => [
                'Creatures met by rarity (%)' => self::rarityRows($foes, $runs),
                'Gear drops by rarity (%)' => self::rarityRows($drops, max(1, $items)),
                'Gear drops by rarity per 1,000 fights' => array_map(fn ($v) => round($v * $items / 100 * 1000 / $runs, 3), self::rarityRows($drops, max(1, $items))),
            ],
        ];
    }

    private function huntPlayer(array $p, int $level): Combatant
    {
        if (! empty($p['character'])) {
            $c = Character::query()->whereHas('user', fn ($q) => $q->where('name', $p['character']))->first()
                ?? (is_numeric($p['character']) ? Character::find((int) $p['character']) : null)
                ?? throw ValidationException::withMessages(['params.character' => 'No character by that name.']);
            $me = $c->huntCombatant(['atk' => 0, 'def' => 0, 'hp' => 0]);

            return new Combatant($me->name, $me->level, $me->atk, $me->def, $me->maxHp, $me->maxHp, $me->effects);
        }
        $train = self::int($p, 'train_pct', 100, 0, 100) / 100;
        $rarity = Balance::capRarity(self::int($p, 'gear_rarity', 1, 1, 6), Balance::gearTierLevel($level));
        $plus = self::int($p, 'plus', 0, 0, (int) config('game.workshop.max_plus'));
        $tier = Balance::gearTierLevel($level);
        $m = (float) config('game.item_rarity_mult')[$rarity];
        $gear = ['atk' => 0, 'def' => 0, 'hp' => 0];
        foreach (config('game.gear_stat_per_level') as $per) {
            foreach ($gear as $s => $_) {
                $gear[$s] += Item::upgraded((int) max(0, round($tier * $per[$s] * $m)), $plus, (int) config('game.workshop.stat_pct'));
            }
        }
        $trained = fn (string $stat, int $base) => (int) round($base + (Balance::trainCap($stat, $level) - $base) * $train);

        return new Combatant('Player', $level, $trained('atk', 1) + $gear['atk'], $trained('def', 1) + $gear['def'], $trained('max_hp', 100) + $gear['hp'], 0);
    }

    /** A solo hunt fight, as HuntService fights one. @return array{0:string, 1:int} */
    private function battle(Combatant $me, Combatant $foe): array
    {
        $round = 0;
        $max = (int) config('game.max_rounds');
        while ($me->hp > 0 && $foe->hp > 0 && $round < $max) {
            $round++;
            $hit = $this->b->rollHuntDamage($me, $foe);
            $foe->hp -= $hit->damage;
            if (($steal = $me->effect('lifesteal_pct')) > 0 && $hit->damage > 0) {
                $me->hp = min($me->maxHp, $me->hp + (int) ceil($hit->damage * $steal / 100));
            }
            if ($foe->hp <= 0) {
                break;
            }
            $back = $this->b->rollHuntDamage($foe, $me);
            $me->hp -= $back->damage;
            $foe->hp -= Balance::thorns($me, $back);
        }

        return [$foe->hp <= 0 ? 'win' : ($me->hp <= 0 ? 'loss' : 'draw'), $round];
    }

    private function goldDrop(): int
    {
        $drops = config('game.gold_drops');
        krsort($drops);
        $roll = $this->b->rng()->int(1, 100_000_000);
        $acc = 0;
        foreach ($drops as $gold => $pct) {
            $acc += (int) round($pct * 1_000_000);
            if ($roll <= $acc) {
                return (int) $gold;
            }
        }

        return 0;
    }

    /** Opening crates of a tier one after another at a level, pity carried between openings. */
    private function crates(array $p, int $runs): array
    {
        $level = self::int($p, 'level', 65, 1, (int) config('game.level_cap'));
        $tier = self::int($p, 'tier', 1, 1, max(array_keys(config('game.crate_tiers'))));
        $pityActive = Balance::maxRarityForLevel($level) >= 5;
        $pity = $pityTriggers = 0;
        $counts = [];
        $gaps = [];
        $since = 0;
        $threshold = (int) config('game.pity_threshold');
        for ($i = 0; $i < $runs; $i++) {
            if ($pityActive && $pity + 1 >= $threshold) {
                $pityTriggers++;
            }
            $r = Balance::capRarity($this->b->rollCrateRarity($tier, $pityActive ? $pity : 0), $level);
            $counts[$r] = ($counts[$r] ?? 0) + 1;
            $since++;
            if ($r >= 5) {
                $gaps[] = $since;
                $since = 0;
            }
            if ($pityActive) {
                $pity = $r >= 5 ? 0 : $pity + 1;
            }
        }
        $epicPlus = array_sum(array_filter($counts, fn ($r) => $r >= 4, ARRAY_FILTER_USE_KEY));
        $legPlus = array_sum(array_filter($counts, fn ($r) => $r >= 5, ARRAY_FILTER_USE_KEY));
        $gap = self::spread($gaps);

        return [
            'metrics' => [
                'Pity active' => $pityActive ? 'Yes' : 'No',
                'Pity triggers per 1,000 opens' => round($pityTriggers * 1000 / $runs, 2),
                'Opens per Epic or better' => $epicPlus ? round($runs / $epicPlus, 1) : null,
                'Opens per Legendary or better' => $legPlus ? round($runs / $legPlus, 1) : null,
                'Opens between Legendaries (median)' => $gap['median'],
                'Opens between Legendaries (90th percentile)' => $gap['p90'],
            ],
            'tables' => ['Prize rarity (%)' => self::rarityRows($counts, $runs)],
        ];
    }

    /** Upgrading one item from +from to +target again and again. */
    private function workshop(array $p, int $runs): array
    {
        $max = (int) config('game.workshop.max_plus');
        $rarity = self::int($p, 'rarity', 1, 1, 6);
        $from = self::int($p, 'from', 0, 0, $max - 1);
        $target = self::int($p, 'target', 10, $from + 1, $max);
        $ws = app(WorkshopService::class);
        foreach (range($from + 1, $target) as $l) {
            if ((int) config("game.workshop.success.$l", 0) <= 0) {
                throw ValidationException::withMessages(['target' => "+$l has a 0% success chance, so +$target can never be reached."]);
            }
        }
        $golds = $tries = $drops = [];
        for ($i = 0; $i < $runs; $i++) {
            $plus = $from;
            $gold = $n = $dropped = 0;
            while ($plus < $target && $n < 10000) {
                $n++;
                $gold += $ws->cost($plus + 1, $rarity);
                $o = $ws->odds($plus);
                $roll = $this->b->rng()->int(1, 100);
                if ($roll <= $o['great']) {
                    $plus = min($max, $plus + 2);
                } elseif ($roll <= $o['great'] + $o['success']) {
                    $plus++;
                } elseif ($o['fail_drops']) {
                    $plus--;
                    $dropped++;
                }
            }
            $golds[] = $gold;
            $tries[] = $n;
            $drops[] = $dropped;
        }
        $g = self::spread($golds);
        $t = self::spread($tries);

        return [
            'metrics' => [
                'Gold (average)' => $g['mean'], 'Gold (median)' => $g['median'], 'Gold (90th percentile)' => $g['p90'], 'Gold (worst run)' => $g['max'],
                'Attempts (average)' => $t['mean'], 'Attempts (median)' => $t['median'], 'Attempts (90th percentile)' => $t['p90'],
                'Levels lost to failures (average)' => self::spread($drops)['mean'],
            ],
            'tables' => [
                'Cost and chance per attempt' => collect(range($from + 1, $target))->mapWithKeys(fn ($l) => [
                    "+$l" => $ws->cost($l, $rarity).' gold · '.config("game.workshop.success.$l", 0).'%',
                ])->all(),
            ],
        ];
    }

    /** Reforging an item until its suffix is at least min_suffix rarity. */
    private function reforge(array $p, int $runs): array
    {
        $rarity = self::int($p, 'rarity', 4, 1, 6);
        $want = self::int($p, 'min_suffix', 4, 1, 6);
        $odds = config('game.reforge.odds');
        $have = array_unique(array_column(config('game.reforge.suffixes'), 'rarity'));
        $cost = (int) (config('game.reforge.gold')[$rarity] ?? 0);
        $total = (int) round(array_sum($odds) * 10);
        // A rolled rarity with no suffixes falls to the next one down that has some.
        $lands = function (int $r) use ($have) {
            while ($r > 1 && ! in_array($r, $have)) {
                $r--;
            }

            return $r;
        };
        if (! collect($odds)->contains(fn ($w, $k) => round($w * 10) > 0 && $lands((int) $k) >= $want)) {
            throw ValidationException::withMessages(['min_suffix' => 'No suffix of that rarity or better can be rolled with these odds.']);
        }
        $counts = [];
        $tries = [];
        $rolls = 0;
        for ($i = 0; $i < $runs; $i++) {
            $n = 0;
            do {
                $n++;
                $roll = $this->b->rng()->int(1, max(1, $total));
                $r = array_key_last($odds);
                foreach ($odds as $k => $w) {
                    $roll -= (int) round($w * 10);
                    if ($roll <= 0) {
                        $r = $k;
                        break;
                    }
                }
                $r = $lands((int) $r);
                $counts[$r] = ($counts[$r] ?? 0) + 1;
            } while ($r < $want && $n < 100000);
            $rolls += $n;
            $tries[] = $n;
        }
        $t = self::spread($tries);

        return [
            'metrics' => [
                'Gold per reforge' => $cost,
                'Reforges needed (average)' => $t['mean'], 'Reforges needed (median)' => $t['median'], 'Reforges needed (90th percentile)' => $t['p90'],
                'Gold needed (average)' => round($t['mean'] * $cost, 1), 'Gold needed (90th percentile)' => $t['p90'] * $cost,
            ],
            'tables' => ['Suffix rarity per reforge (%)' => self::rarityRows($counts, $rolls)],
        ];
    }

    /** Raid or world-boss clears: how often an earned Epic becomes Legendary. */
    private function raids(array $p, int $runs): array
    {
        $weekly = ! empty($p['weekly']);
        $perMille = (int) config($weekly ? 'game.raids.weekly_legendary_per_mille' : 'game.raids.legendary_per_mille');
        $leg = 0;
        $gaps = [];
        $since = 0;
        for ($i = 0; $i < $runs; $i++) {
            $since++;
            if ($this->b->rng()->int(1, 1000) <= $perMille) {
                $leg++;
                $gaps[] = $since;
                $since = 0;
            }
        }
        $g = self::spread($gaps);

        return [
            'metrics' => [
                'Legendary chance per clear (%)' => round($perMille / 10, 2),
                'Legendaries per 1,000 clears' => round($leg * 1000 / $runs, 2),
                'Clears per Legendary (median)' => $g['median'],
                'Clears per Legendary (90th percentile)' => $g['p90'],
                'Players with no Legendary after 100 clears (%)' => round(100 * (1 - $perMille / 1000) ** 100, 2),
            ],
            'tables' => ['Loot per clear (%)' => ['Epic' => self::pct($runs - $leg, $runs), 'Legendary' => self::pct($leg, $runs)]],
        ];
    }

    /** Silver and gold to train every stat up to its cap at a level. */
    private function training(array $p, int $runs): array
    {
        $level = self::int($p, 'level', 30, 1, (int) config('game.level_cap'));
        $rows = [];
        $silver = $gold = 0;
        foreach (config('game.train') as $stat => $def) {
            $s = $g = 0;
            for ($v = $def['base']; $v < Balance::trainCap($stat, $level); $v += $def['step']) {
                [$amount, $currency] = Balance::trainPrice($stat, $v);
                $currency === 'gold' ? $g += $amount : $s += $amount;
            }
            $rows[$def['label']] = number_format($s).' silver · '.number_format($g).' gold';
            $silver += $s;
            $gold += $g;
        }

        return [
            'metrics' => ['Total silver' => $silver, 'Total gold' => $gold],
            'tables' => ['Cost to the cap at level '.$level => $rows],
        ];
    }
}
