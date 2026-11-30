<?php

namespace Tests\Unit;

use App\Game\Balance;
use App\Game\Combatant;
use App\Game\Rng;
use Tests\TestCase;

class BalanceTest extends TestCase
{
    protected bool $seed = false;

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

    public function test_xp_curve_matches_the_original_game(): void
    {
        $this->assertSame(50, Balance::xpForLevel(1));
        $this->assertSame((int) floor(20 * 50 ** 1.75 + 30 * 50), Balance::xpForLevel(50));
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
