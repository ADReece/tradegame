<?php

namespace Tests\Unit;

use App\Game\Balance;
use App\Game\Combatant;
use App\Game\Rng;
use Tests\TestCase;

class BalanceTest extends TestCase
{
    private function fixed(int $int, float $float = 0.5): Rng
    {
        return new class($int, $float) implements Rng
        {
            public function __construct(private int $i, private float $f) {}

            public function int(int $min, int $max): int
            {
                return max($min, min($max, $this->i));
            }

            public function float(): float
            {
                return $this->f;
            }

            public function pick(array $items): mixed
            {
                return array_values($items)[0];
            }
        };
    }

    /** Returns the given floats in order (then repeats the last); ints come from $int. */
    private function seq(array $floats, int $int = 100): Rng
    {
        return new class($floats, $int) implements Rng
        {
            public function __construct(private array $f, private int $i) {}

            public function int(int $min, int $max): int
            {
                return max($min, min($max, $this->i));
            }

            public function float(): float
            {
                return count($this->f) > 1 ? array_shift($this->f) : $this->f[0];
            }

            public function pick(array $items): mixed
            {
                return array_values($items)[0];
            }
        };
    }

    public function test_pvp_swings_can_miss_be_dodged_parried_or_blocked(): void
    {
        $a = new Combatant('a', 10, 20, 20, 100, 100);
        $d = new Combatant('d', 10, 20, 20, 100, 100); // equal: r = 0.5
        // Equal levels: 88% to hit. Equal stats: dodge 10%, parry 8%, block 16%.
        $this->assertEqualsWithDelta(0.88, Balance::pvpHitChance($a, $d), 1e-9);
        $this->assertEqualsWithDelta(['dodge' => 0.10, 'parry' => 0.08, 'block' => 0.16], Balance::pvpAvoidance($a, $d), 1e-9);

        $this->assertSame('miss', (new Balance($this->seq([0.95])))->rollPvpAttack($a, $d)->result);
        $dodge = (new Balance($this->seq([0.1, 0.05])))->rollPvpAttack($a, $d);
        $this->assertSame(['dodge', 0, true], [$dodge->result, $dodge->damage, $dodge->dodged]);
        $this->assertSame('parry', (new Balance($this->seq([0.1, 0.12])))->rollPvpAttack($a, $d)->result);
        // 20 * 100% + 10 - 20 * 0.35 = 23; blocked = 11.5 -> 12
        $block = (new Balance($this->seq([0.1, 0.2])))->rollPvpAttack($a, $d);
        $this->assertSame(['block', 12], [$block->result, $block->damage]);
        $hit = (new Balance($this->seq([0.1, 0.9])))->rollPvpAttack($a, $d);
        $this->assertSame(['hit', 23], [$hit->result, $hit->damage]);
    }

    public function test_pvp_avoidance_scales_with_defence_and_hit_chance_with_level(): void
    {
        $att = new Combatant('a', 10, 20, 5, 100, 100);
        $soft = Balance::pvpAvoidance($att, new Combatant('soft', 10, 5, 5, 100, 100));
        $tank = Balance::pvpAvoidance($att, new Combatant('tank', 10, 5, 80, 100, 100));
        foreach (['dodge', 'parry', 'block'] as $k) {
            $this->assertGreaterThan($soft[$k], $tank[$k], $k);
        }
        $this->assertGreaterThan(
            Balance::pvpHitChance(new Combatant('low', 5, 1, 1, 1, 1), new Combatant('d', 10, 1, 1, 1, 1)),
            Balance::pvpHitChance(new Combatant('high', 15, 1, 1, 1, 1), new Combatant('d', 10, 1, 1, 1, 1)),
        );
        $this->assertSame(0.65, Balance::pvpHitChance(new Combatant('a', 1, 1, 1, 1, 1), new Combatant('d', 60, 1, 1, 1, 1)));
        $this->assertSame(0.97, Balance::pvpHitChance(new Combatant('a', 60, 1, 1, 1, 1), new Combatant('d', 1, 1, 1, 1, 1)));
        $this->assertSame(0.5, Balance::pvpAvoidance($att, new Combatant('d', 1, 1, 1, 1, 1, ['dodge_pct' => 90]))['dodge']);
    }

    public function test_xp_curve_is_the_original_game_times_the_level_multiplier(): void
    {
        config(['game.leveling.level_mult' => 3]);
        $this->assertSame(150, Balance::xpForLevel(1));
        $this->assertSame((int) floor(3 * (20 * 50 ** 1.75 + 30 * 50)), Balance::xpForLevel(50));
        config(['game.leveling.level_mult' => 1]);
        $this->assertSame(50, Balance::xpForLevel(1));
    }

    public function test_damage_roll_uses_attack_level_and_defence(): void
    {
        $b = new Balance($this->fixed(100));
        $hit = $b->rollDamage(new Combatant('a', 10, 20, 5, 100, 100), new Combatant('d', 10, 10, 20, 100, 100));
        // 20 * 100% + 10 - 20 * 0.35 = 23
        $this->assertSame(23, $hit->damage);
        $this->assertFalse($hit->crit);
    }

    public function test_damage_is_at_least_one_and_dodge_returns_zero(): void
    {
        $b = new Balance($this->fixed(1));
        $this->assertSame(1, $b->rollDamage(new Combatant('a', 1, 1, 1, 1, 1), new Combatant('d', 1, 1, 999, 1, 1))->damage);
        $hit = $b->rollDamage(new Combatant('a', 1, 50, 1, 1, 1), new Combatant('d', 1, 1, 1, 1, 1, ['dodge_pct' => 10]));
        $this->assertTrue($hit->dodged);
        $this->assertSame(0, $hit->damage);
    }

    public function test_pity_guarantees_legendary_or_better(): void
    {
        $b = new Balance($this->fixed(99));
        $this->assertGreaterThanOrEqual(5, $b->rollCrateRarity(1, config('game.pity_threshold') - 1));
    }

    public function test_training_costs_and_caps(): void
    {
        $this->assertSame(12, Balance::trainCap('atk', 10));
        $this->assertSame(200, Balance::trainCap('max_hp', 10));
        $this->assertSame(104, Balance::trainCost('atk', 1));
        $this->assertSame(250, Balance::trainCost('max_hp', 100));

        // Every fifth training level costs its number in gold; the rest silver.
        $this->assertSame([104, 'silver'], Balance::trainPrice('atk', 1));
        $this->assertSame([5, 'gold'], Balance::trainPrice('atk', 5));
        $this->assertSame([10, 'gold'], Balance::trainPrice('def', 10));
        $this->assertSame('silver', Balance::trainPrice('atk', 6)[1]);
        $this->assertSame([5, 'gold'], Balance::trainPrice('max_hp', 140));
        $this->assertSame([15, 'gold'], Balance::trainPrice('max_energy', 170));
        $this->assertSame([Balance::trainCost('max_hp', 150), 'silver'], Balance::trainPrice('max_hp', 150));
    }

    public function test_rating_delta_is_bigger_for_upsets(): void
    {
        $this->assertGreaterThan(Balance::ratingDelta(1000, 500), Balance::ratingDelta(500, 1000));
        $this->assertGreaterThanOrEqual(2, Balance::ratingDelta(3000, 100));
    }

    public function test_drop_rarity_never_exceeds_the_enemy(): void
    {
        $b = new Balance(new \App\Game\RandomRng);
        for ($i = 0; $i < 300; $i++) {
            $this->assertLessThanOrEqual(2, $b->rollDropRarity(2));
        }
    }
}
