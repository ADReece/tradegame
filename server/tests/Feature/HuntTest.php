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
        $c->forceFill(['hunt_enemy_id' => $weakest->id])->save();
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
}
