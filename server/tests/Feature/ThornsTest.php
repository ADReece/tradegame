<?php

namespace Tests\Feature;

use App\Game\Balance;
use App\Game\Combatant;
use App\Models\Item;
use App\Services\Game\HuntService;
use App\Services\Game\PvpService;
use Tests\TestCase;

/** Thorns (thorns_pct): a share of each blow you take, before your defence, is thrown back at the attacker. */
class ThornsTest extends TestCase
{
    private function fighter(string $name, int $atk, int $def, int $hp, array $fx = [], int $level = 20): Combatant
    {
        return new Combatant($name, $level, $atk, $def, $hp, $hp, $fx);
    }

    public function test_thorns_reflect_the_blow_before_defence(): void
    {
        $b = app(Balance::class);
        $att = $this->fighter('a', 200, 0, 100);
        $tank = $this->fighter('t', 0, 100_000, 100, ['thorns_pct' => 20]);
        foreach (['rollHuntDamage', 'rollDamage', 'rollPvpAttack'] as $roll) {
            for ($i = 0; $i < 20; $i++) {
                $hit = $b->{$roll}($att, $tank);
                if ($hit->avoided()) {
                    $this->assertSame(0, Balance::thorns($tank, $hit), "$roll: nothing for a blow that missed");
                    continue;
                }
                $this->assertSame((int) max(1, round($hit->raw * 0.2)), Balance::thorns($tank, $hit), $roll);
                $this->assertGreaterThan($hit->damage, Balance::thorns($tank, $hit), "$roll: armour cut the blow, not the thorns");
            }
        }
    }

    public function test_thorns_are_capped_and_need_a_landed_blow(): void
    {
        $b = app(Balance::class);
        $hit = $b->rollHuntDamage($this->fighter('a', 100, 0, 100), $this->fighter('d', 0, 0, 100));
        $this->assertSame((int) round($hit->raw * 0.4), Balance::thorns($this->fighter('d', 0, 0, 100, ['thorns_pct' => 90]), $hit), 'all gear together: 40% at most');
        $this->assertSame(0, Balance::thorns($this->fighter('d', 0, 0, 100), $hit));
        $this->assertSame(0, Balance::thorns($this->fighter('d', 0, 0, 100, ['thorns_pct' => 30]), new \App\Game\Hit(0, dodged: true)));

        // One item gives 25% at most, upgrades included.
        $crown = Item::where('name', 'Briar Crown')->firstOrFail();
        $this->assertSame(12, $crown->gearEffects()['thorns_pct']);
        $this->assertLessThanOrEqual(25, Item::where('name', 'Heart of the Bramble')->firstOrFail()->withPlus(15)->gearEffects()['thorns_pct']);
    }

    public function test_creatures_that_hit_you_take_thorns_damage(): void
    {
        $hunts = app(HuntService::class);
        $battle = new \ReflectionMethod($hunts, 'battle');
        $foe = fn () => $this->fighter('Brute', 120, 0, 1000);
        $avgDealt = function (array $fx) use ($battle, $hunts, $foe) {
            $sum = 0;
            for ($i = 0; $i < 20; $i++) {
                $sum += $battle->invoke($hunts, $this->fighter('me', 1, 50, 5000, $fx), $foe(), 'Brute')['dealt'][0];
            }

            return $sum / 20;
        };
        // A feeble hitter barely scratches it; with thorns, its own blows bring it down.
        $this->assertLessThan(800, $avgDealt([]));
        $this->assertSame(1000.0, (float) $avgDealt(['thorns_pct' => 30]));

        // Thorns alone can finish a creature.
        $log = new \App\Game\BattleLog;
        $r = $battle->invoke($hunts, $this->fighter('me', 1, 0, 100_000, ['thorns_pct' => 40]), $this->fighter('Brute', 100, 0, 150), 'Brute', $log);
        $this->assertSame('win', $r['outcome']);
        $this->assertStringContainsString('Your thorns hit back for', implode(' ', $log->messages()));
    }

    public function test_attacking_a_thorny_player_hurts(): void
    {
        $pvp = app(PvpService::class);
        $fight = new \ReflectionMethod($pvp, 'fight');
        // Against someone who barely hits back, your own blows are what wear you down.
        $rounds = function (array $fx) use ($fight, $pvp) {
            $sum = 0;
            for ($i = 0; $i < 20; $i++) {
                $r = $fight->invoke($pvp, $this->fighter('me', 80, 10, 400), $this->fighter('them', 1, 10, 100_000, $fx));
                $this->assertSame($fx ? 'loss' : $r['outcome'], $r['outcome']);
                $sum += $r['rounds'];
            }

            return $sum / 20;
        };
        $this->assertLessThan($rounds([]) * 0.6, $rounds(['thorns_pct' => 30]));
    }
}
