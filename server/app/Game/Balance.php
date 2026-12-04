<?php

namespace App\Game;

/**
 * The game's formulas. Pure functions of their inputs plus the Rng, so they
 * can be tested deterministically.
 */
final class Balance
{
    public function __construct(private readonly Rng $rng) {}

    public static function xpForLevel(int $level): int
    {
        return (int) floor(config('game.leveling.level_mult', 1) * (20 * $level ** 1.75 + 30 * $level));
    }

    public static function rarityMult(int $rarity): float
    {
        return (float) (config('game.enemy_rarity_mult')[$rarity] ?? 1.0);
    }

    public static function enemyXp(int $level, int $rarity, int $bonusXp = 0): int
    {
        return (int) ceil(8 * $level ** 1.35 * self::rarityMult($rarity)) + $bonusXp;
    }

    public function enemySilver(int $level, int $rarity): int
    {
        return (int) round((12 * $level + $this->rng->int(0, 6 * $level) + 5) * self::rarityMult($rarity));
    }

    /**
     * Stats for an enemy. Raid bosses keep the original, steeper curve; hunt
     * creatures use config('game.enemy_curve'), sized to the gear tier you can
     * wear at their level (see the config for the shape).
     *
     * @return array{hp:int,atk:int,def:int}
     */
    public static function enemyStats(int $level, int $rarity, bool $boss = false): array
    {
        if ($boss) {
            $m = self::rarityMult($rarity);
            $c = ['hp_base' => 15, 'hp_per_level' => 9, 'hp_quad' => 0.08, 'atk_base' => 0, 'atk_per_level' => 1.5, 'atk_rarity' => 0.35, 'def_per_level' => 1.2];
            $L = $level;
            $bm = $m;
        } else {
            $m = (float) (config('game.hunt_rarity_mult')[$rarity] ?? 1.0);
            $c = config('game.enemy_curve');
            $L = $level - $c['tier_weight'] * ($level - self::gearTierLevel($level));
            $bm = $m ** $c['base_pow'];
        }

        return [
            'hp' => (int) max(10, round($c['hp_base'] * $bm + ($c['hp_per_level'] * $L + $c['hp_quad'] * $L * $L) * $m)),
            'atk' => (int) max(1, round(($c['atk_base'] * $bm / $m + $c['atk_per_level'] * $L) * (1 + ($m - 1) * $c['atk_rarity']))),
            'def' => (int) max(1, round($c['def_per_level'] * $L)),
        ];
    }

    /** The level the best gear tier wearable at $level starts at. */
    public static function gearTierLevel(int $level): int
    {
        $tier = 1;
        foreach (config('game.gear_tier_levels') as $t) {
            if ($t <= $level) {
                $tier = $t;
            }
        }

        return $tier;
    }

    /** Chance (0..1) that a PvP swing from $att connects with $def. */
    public static function pvpHitChance(Combatant $att, Combatant $def, ?array $c = null): float
    {
        $c ??= config('game.pvp_combat');

        return max($c['hit_min'], min($c['hit_max'], $c['hit_base'] + $c['hit_per_level'] * ($att->level - $def->level)));
    }

    /**
     * Chances (0..1) that $def dodges, parries or blocks a swing that would
     * otherwise land, scaling with their defence against $att's attack.
     *
     * @return array{dodge:float, parry:float, block:float}
     */
    public static function pvpAvoidance(Combatant $att, Combatant $def, ?array $c = null): array
    {
        $c ??= config('game.pvp_combat');
        $r = $def->def / max(1, $def->def + $att->atk);

        return [
            'dodge' => min(0.5, $c['dodge'][0] + $c['dodge'][1] * $r + $def->effect('dodge_pct') / 100),
            'parry' => $c['parry'][0] + $c['parry'][1] * $r,
            'block' => $c['block'][0] + $c['block'][1] * $r,
        ];
    }

    /** One PvP swing from $att at $def: miss, dodge, parry, block or a clean hit. */
    public function rollPvpAttack(Combatant $att, Combatant $def): Hit
    {
        $c = config('game.pvp_combat');
        if ($this->rng->float() >= self::pvpHitChance($att, $def, $c)) {
            return new Hit(0, result: 'miss');
        }
        $avoid = self::pvpAvoidance($att, $def, $c);
        $x = $this->rng->float();
        if ($x < $avoid['dodge']) {
            return new Hit(0, dodged: true, result: 'dodge');
        }
        if ($x < $avoid['dodge'] + $avoid['parry']) {
            return new Hit(0, result: 'parry');
        }
        $blocked = $x < $avoid['dodge'] + $avoid['parry'] + $avoid['block'];

        $raw = $att->atk * $this->rng->int($c['variance'][0], $c['variance'][1]) / 100 + $att->level;
        $dmg = $raw - $def->def * 0.35;
        $crit = false;
        if ($att->effect('crit_pct') > 0 && $this->rng->int(1, 100) <= min(75, $att->effect('crit_pct'))) {
            $dmg *= 1.6;
            $raw *= 1.6;
            $crit = true;
        }
        if ($blocked) {
            $dmg *= 1 - $c['block_reduction'];
        }

        return new Hit((int) max(1, round($dmg)), $crit, result: $blocked ? 'block' : 'hit', raw: (int) max(1, round($raw)));
    }

    /** One blow from $att to $def in a hunt (see config game.hunt_combat). */
    public function rollHuntDamage(Combatant $att, Combatant $def): Hit
    {
        if ($def->effect('dodge_pct') > 0 && $this->rng->int(1, 100) <= min(50, $def->effect('dodge_pct'))) {
            return new Hit(0, dodged: true);
        }
        $c = config('game.hunt_combat');
        $gap = max($c['gap_min_pct'], min($c['gap_max_pct'], 100 + $c['level_gap_pct'] * ($att->level - $def->level))) / 100;
        $k = $c['armour_base'] + $c['armour_per_level'] * $att->level;
        $raw = ($att->atk * $this->rng->int($c['variance'][0], $c['variance'][1]) / 100 + $c['level_add'] * $att->level) * $gap;
        $crit = false;
        if ($att->effect('crit_pct') > 0 && $this->rng->int(1, 100) <= min(75, $att->effect('crit_pct'))) {
            $raw *= 1.6;
            $crit = true;
        }

        return new Hit((int) max(1, round($raw * $k / ($k + max(0, $def->def)))), $crit, raw: (int) max(1, round($raw)));
    }

    /** One blow from $att to $def in a raid. */
    public function rollDamage(Combatant $att, Combatant $def, float $mult = 1.0): Hit
    {
        if ($def->effect('dodge_pct') > 0 && $this->rng->int(1, 100) <= min(50, $def->effect('dodge_pct'))) {
            return new Hit(0, dodged: true);
        }
        $raw = $att->atk * $this->rng->int(90, 110) / 100 + $att->level;
        $dmg = $raw - $def->def * 0.35;
        $crit = false;
        if ($att->effect('crit_pct') > 0 && $this->rng->int(1, 100) <= min(75, $att->effect('crit_pct'))) {
            $dmg *= 1.6;
            $raw *= 1.6;
            $crit = true;
        }

        return new Hit((int) max(1, round($dmg * $mult)), $crit, raw: (int) max(1, round($raw * $mult)));
    }

    /**
     * Damage thrown back at the attacker by $def's thorns: thorns_pct% of the
     * blow before $def's defence cut it (capped at config game.thorns_max_pct),
     * dealt straight to the attacker. Nothing for a blow that didn't land.
     */
    public static function thorns(Combatant $def, Hit $hit): int
    {
        $pct = min((int) config('game.thorns_max_pct'), $def->effect('thorns_pct'));

        return $pct > 0 && $hit->raw > 0 ? (int) max(1, round($hit->raw * $pct / 100)) : 0;
    }

    /** @return array{0:int,1:int} level window for hunting at $level */
    public static function huntLevelWindow(int $level): array
    {
        return [max(1, $level - 4), $level + min(3, 1 + intdiv($level, 8))];
    }

    /** Highest enemy rarity that may appear in a hunt (1..6). */
    public function rollHuntRarity(): int
    {
        $r = $this->rng->int(1, 1000);
        $acc = 0;
        foreach (config('game.hunt_rarity_roll') as $rarity => $perMille) {
            $acc += $perMille;
            if ($r <= $acc) {
                return (int) $rarity;
            }
        }

        return 1;
    }

    public static function lootChance(int $rarity, int $lootPct): float
    {
        $base = (float) (config('game.loot_chance')[$rarity] ?? 0.2);

        return min(1.0, $base + $lootPct / 100);
    }

    public function lootCount(int $rarity): int
    {
        $r = $this->rng->int(1, 100);
        $bonus = max(0, $rarity - 3);

        return match (true) {
            $r <= 2 + $bonus * 4 => 3,
            $r <= 12 + $bonus * 8 => 2,
            default => 1,
        };
    }

    /** Rarity of a dropped item, never above the enemy's own. */
    public function rollDropRarity(int $cap): int
    {
        $weights = config('game.drop_weights');
        ksort($weights);
        $total = array_sum(array_filter($weights, fn ($r) => $r <= $cap, ARRAY_FILTER_USE_KEY));
        $roll = $this->rng->int(1, max(1, $total));
        foreach ($weights as $r => $w) {
            if ($r > $cap) {
                break;
            }
            $roll -= $w;
            if ($roll <= 0) {
                return $r;
            }
        }

        return 1;
    }

    public static function crateChance(int $rarity, int $cratePct): float
    {
        $base = (float) (config('game.crate_chance')[$rarity] ?? 0.03);

        return min(1.0, $base * (1 + $cratePct / 100));
    }

    public static function crateTierForLevel(int $level): int
    {
        return $level >= 60 ? 3 : ($level >= 25 ? 2 : 1);
    }

    public static function trainCap(string $stat, int $level): int
    {
        return match ($stat) {
            'atk', 'def' => $level + 2,
            'max_hp' => 100 + 10 * $level,
            'max_energy' => 100 + 5 * $level,
            default => 0,
        };
    }

    /** The rarest item rarity that exists at item level $level (config game.rarity_min_level). */
    public static function maxRarityForLevel(int $level): int
    {
        $max = 6;
        foreach (config('game.rarity_min_level') as $rarity => $min) {
            if ($level < $min) {
                $max = min($max, $rarity - 1);
            }
        }

        return $max;
    }

    /** $rarity, lowered to the rarest that exists at item level $level. */
    public static function capRarity(int $rarity, int $level): int
    {
        return min($rarity, self::maxRarityForLevel($level));
    }

    /** The training level the next step of $stat from $current reaches (1 for the first step). */
    public static function trainLevel(string $stat, int $current): int
    {
        $def = config("game.train.$stat");

        return intdiv($current - $def['base'], $def['step']) + 1;
    }

    /**
     * What the next step of $stat from $current costs: every train_gold_every-th
     * training level costs its number in gold, the rest silver.
     *
     * @return array{0:int, 1:string} [amount, 'gold'|'silver']
     */
    public static function trainPrice(string $stat, int $current): array
    {
        $level = self::trainLevel($stat, $current);
        $every = (int) config('game.train_gold_every');

        return $every > 0 && $level % $every === 0 ? [$level, 'gold'] : [self::trainCost($stat, $current), 'silver'];
    }

    public static function trainCost(string $stat, int $current): int
    {
        return match ($stat) {
            'atk', 'def' => (int) round(100 * $current * (1 + $current / 25)),
            'max_hp' => (int) round(250 * (($current - 100) / 10 + 1) * (1 + ($current - 100) / 400)),
            'max_energy' => (int) round(400 * (($current - 100) / 5 + 1) * (1 + ($current - 100) / 200)),
            default => PHP_INT_MAX,
        };
    }

    /** Elo-style rating change for the winner (the loser loses the same). */
    public static function ratingDelta(int $winner, int $loser): int
    {
        $expected = 1 / (1 + 10 ** (($loser - $winner) / 400));

        return max(2, (int) round(24 * (1 - $expected)));
    }

    /** Crate rarity for a tier, honouring the pity counter. */
    public function rollCrateRarity(int $tier, int $pity): int
    {
        if ($pity + 1 >= config('game.pity_threshold')) {
            return $this->rng->int(1, 100) <= (int) config('game.pity_mythic_pct') ? 6 : 5;
        }
        $odds = config("game.crate_tiers.$tier.odds");
        $roll = $this->rng->int(1, 10000) / 100;
        $acc = 0;
        foreach ([6, 5, 4, 3, 2] as $r) {
            $acc += $odds[$r];
            if ($roll <= $acc) {
                return $r;
            }
        }

        return 2;
    }

    public function chance(float $p): bool
    {
        return $this->rng->float() < $p;
    }

    public function percent(int $pct): bool
    {
        return $this->rng->int(1, 100) <= $pct;
    }

    public function rng(): Rng
    {
        return $this->rng;
    }
}
