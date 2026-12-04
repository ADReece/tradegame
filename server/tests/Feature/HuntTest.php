<?php

namespace Tests\Feature;

use App\Game\Rng;
use App\Models\Enemy;
use App\Services\Game\HuntService;
use Tests\TestCase;

class HuntTest extends TestCase
{
    public function test_searching_shows_the_enemy_and_odds_without_spending_energy(): void
    {
        $c = $this->player(['level' => 5, 'energy' => 50]);
        $res = $this->actingAsPlayer($c)->postJson('/api/v1/hunt/search')->assertOk()
            ->assertJsonStructure(['encounter' => ['enemy' => ['name', 'level', 'hp', 'atk', 'def'], 'odds' => ['win', 'loss', 'draw', 'average_rounds', 'simulations'], 'energy' => ['win', 'loss', 'draw', 'flee'], 'can_fight']]);
        $this->assertSame(50, $res->json('character.energy'));
        $this->assertEqualsWithDelta(100, $res->json('encounter.odds.win') + $res->json('encounter.odds.loss') + $res->json('encounter.odds.draw'), 2, 'odds add up (within rounding)');

        // Searching again (or reloading) shows the same enemy: no free rerolls.
        $again = $this->postJson('/api/v1/hunt/search')->assertOk();
        $this->assertSame($res->json('encounter.enemy.id'), $again->json('encounter.enemy.id'));
        $this->assertSame($res->json('encounter.enemy.id'), $this->getJson('/api/v1/hunt')->json('encounter.enemy.id'));
    }

    public function test_fleeing_costs_a_little_energy_and_clears_the_enemy(): void
    {
        $c = $this->player(['energy' => 50]);
        $this->actingAsPlayer($c)->postJson('/api/v1/hunt/search')->assertOk();
        $res = $this->postJson('/api/v1/hunt/flee')->assertOk()->assertJsonStructure(['fled' => ['name']]);
        $this->assertSame(50 - config('game.energy.search'), $res->json('character.energy'));
        $this->assertNull($this->getJson('/api/v1/hunt')->json('encounter'));
        $this->postJson('/api/v1/hunt/flee')->assertUnprocessable();
    }

    public function test_you_must_search_before_fighting_and_a_fight_ends_the_encounter(): void
    {
        $c = $this->player(['atk' => 500, 'def' => 200]);
        $this->actingAsPlayer($c)->postJson('/api/v1/hunt/fight')->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'Search the wilds first'));
        $found = $this->postJson('/api/v1/hunt/search')->json('encounter.enemy.id');
        $this->assertSame(100, $this->getJson('/api/v1/hunt')->json('encounter.odds.win'));
        $fight = $this->postJson('/api/v1/hunt/fight')->assertOk();
        $this->assertSame($found, $fight->json('enemy.id'));
        $this->assertNull($this->getJson('/api/v1/hunt')->json('encounter'));
    }

    public function test_odds_reflect_current_health(): void
    {
        // Face the weakest creature, so health is what decides the fight.
        $weakest = Enemy::where('is_boss', false)->orderBy('level')->orderBy('rarity')->first();
        $c = $this->player(['level' => 3, 'atk' => 1, 'def' => 1]);
        $this->face($c, $weakest);
        $full = $this->actingAsPlayer($c)->getJson('/api/v1/hunt')->json('encounter.odds');
        $c->refresh()->forceFill(['hp' => 1])->save();
        $hurt = $this->getJson('/api/v1/hunt')->json('encounter.odds');
        $this->assertGreaterThan($full['loss'], $hurt['loss']);
    }

    public function test_a_common_roll_never_finds_a_rarer_enemy(): void
    {
        // Rarity roll of 1000/1000 means "common only".
        $this->app->instance(Rng::class, new class implements Rng
        {
            public function int(int $min, int $max): int { return $max; }
            public function float(): float { return 0.5; }
            public function pick(array $items): mixed { return array_values($items)[0]; }
        });
        $hunts = $this->app->make(HuntService::class);
        $this->assertTrue(Enemy::where('is_boss', false)->whereBetween('level', [1, 3])->where('rarity', '>', 1)->exists(), 'fixture has a rare enemy in range');
        for ($i = 0; $i < 25; $i++) {
            $this->assertSame(1, $hunts->selectEnemy(2)->rarity);
        }
    }

    public function test_a_character_who_outlevels_their_gear_still_finds_creatures_they_can_beat(): void
    {
        // Level 40 with no training and only starter gear: everything in their level window is hopeless.
        $c = $this->player(['level' => 40, 'hp' => 1])->fresh(['equipped.item', 'user']);
        $hunts = $this->app->make(HuntService::class);
        $winPct = new \ReflectionMethod($hunts, 'winPct');
        $me = $c->combatant();
        $full = new \App\Game\Combatant($me->name, $me->level, $me->atk, $me->def, $me->maxHp, $me->maxHp, $me->effects);
        [$lo] = \App\Game\Balance::huntLevelWindow(40);
        $this->assertLessThan(25, $winPct->invoke($hunts, $full, Enemy::where('is_boss', false)->where('rarity', 1)->where('level', $lo)->orderByDesc('hp')->first()), 'fixture: the window is too strong');

        for ($i = 0; $i < 10; $i++) {
            $e = $hunts->selectEnemy($c);
            $this->assertLessThan($lo, $e->level);
            $this->assertGreaterThanOrEqual(20, $winPct->invoke($hunts, $full, $e), "{$e->name} (L{$e->level}) should be beatable from full health");
        }
    }

    public function test_well_matched_characters_hunt_in_their_level_window(): void
    {
        $c = $this->player(['level' => 10, 'atk' => 12, 'def' => 12, 'max_hp' => 200, 'hp' => 200])->fresh(['equipped.item', 'user']);
        $hunts = $this->app->make(HuntService::class);
        [$lo, $hi] = \App\Game\Balance::huntLevelWindow(10);
        $commons = 0;
        for ($i = 0; $i < 20; $i++) {
            $e = $hunts->selectEnemy($c);
            if ($e->level >= $lo && $e->level <= $hi) {
                $commons++;
            }
        }
        $this->assertGreaterThanOrEqual(15, $commons, 'most finds stay in the normal window');
    }

    public function test_creatures_very_rarely_drop_gold(): void
    {
        $this->assertSame([10 => 0.001, 1 => 0.01], config('game.gold_drops'));
        $c = $this->player(['level' => 5, 'atk' => 500, 'def' => 300, 'gold' => 0]);
        $enemy = Enemy::where('is_boss', false)->where('rarity', 1)->orderBy('level')->first();

        config(['game.gold_drops' => [10 => 0, 1 => 0]]);
        $this->face($c->fresh(), $enemy);
        $this->actingAsPlayer($c)->postJson('/api/v1/hunt/fight')->assertOk()->assertJsonPath('rewards.gold', 0);
        $this->assertSame(0, (int) $c->fresh()->gold);

        config(['game.gold_drops' => [10 => 0, 1 => 100]]);
        $this->face($c->fresh(), $enemy);
        $win = $this->postJson('/api/v1/hunt/fight')->assertOk()->assertJsonPath('rewards.gold', 1);
        $this->assertSame(1, (int) $c->fresh()->gold);
        $this->assertContains('gold', array_column($win->json('log'), 'type'));

        config(['game.gold_drops' => [10 => 100, 1 => 0]]);
        $this->face($c->fresh(), $enemy);
        $this->postJson('/api/v1/hunt/fight')->assertOk()->assertJsonPath('rewards.gold', 10);
        $this->assertSame(11, (int) $c->fresh()->gold);
    }

    public function test_characters_above_the_highest_creature_still_find_something(): void
    {
        $top = Enemy::where('is_boss', false)->max('level');
        $hunts = $this->app->make(HuntService::class);
        // The window is empty up here, so the nearest creature is chosen (this used to fail on the unsigned level column).
        $this->assertSame($top, $hunts->selectEnemy($top + 40)->level);
        $c = $this->player(['level' => $top + 40, 'atk' => 5000, 'def' => 5000, 'max_hp' => 50000, 'hp' => 50000]);
        $this->actingAsPlayer($c)->postJson('/api/v1/hunt/search')->assertOk();
    }

    public function test_dying_in_a_hunt_drains_all_your_energy(): void
    {
        $c = $this->player(['level' => 1, 'atk' => 1, 'def' => 0, 'max_hp' => 1, 'hp' => 1, 'energy' => 100]);
        $this->actingAsPlayer($c);
        $this->face($c->fresh(), Enemy::where('is_boss', false)->orderByDesc('level')->first());
        $res = $this->postJson('/api/v1/hunt/fight')->assertOk()->assertJsonPath('outcome', 'loss');
        $this->assertSame(0, (int) $c->fresh()->energy);
        $this->assertSame(0, $res->json('character.energy'));
    }

    public function test_a_fight_costs_ten_energy(): void
    {
        $c = $this->player(['level' => 5, 'atk' => 500, 'def' => 300, 'energy' => 100]);
        $this->actingAsPlayer($c)->getJson('/api/v1/hunt')->assertOk()->assertJsonPath('energy.fight', 10)->assertJsonPath('energy.flee', 2);
        $this->face($c->fresh(), Enemy::where('is_boss', false)->orderBy('level')->first());
        $this->postJson('/api/v1/hunt/fight')->assertOk()->assertJsonPath('outcome', 'win');
        $this->assertSame(90, (int) $c->fresh()->energy);

        $c->update(['energy' => 9]);
        $this->postJson('/api/v1/hunt/search')->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'too tired'));
    }

    public function test_hunts_never_drop_pets_or_trinkets(): void
    {
        foreach ([[2, 10], [3, 25], [4, 40], [5, 80]] as [$rarity, $level]) {
            for ($i = 0; $i < 10; $i++) {
                $this->assertContains(\App\Services\Game\HuntService::pickDrop($rarity, $level)?->slot, [1, 2, 3]);
            }
        }
    }
}
