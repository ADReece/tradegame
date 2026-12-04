<?php

namespace Tests\Feature;

use App\Game\Balance;
use App\Models\Item;
use App\Services\Game\CharacterService;
use Tests\TestCase;

class CharacterTest extends TestCase
{
    public function test_hunting_costs_energy_and_returns_a_structured_log(): void
    {
        $c = $this->player(['atk' => 60, 'level' => 5]);
        $this->actingAsPlayer($c)->postJson('/api/v1/hunt/search')->assertOk();
        $res = $this->postJson('/api/v1/hunt/fight')->assertOk()
            ->assertJsonStructure(['outcome', 'enemy' => ['name', 'level', 'rarity_name', 'zone'], 'rounds', 'rewards' => ['silver', 'xp', 'items'], 'log' => [['type', 'message', 'data']], 'character' => ['energy', 'hp']]);
        $this->assertContains($res->json('outcome'), ['win', 'loss', 'draw']);
        $this->assertLessThan(100, $res->json('character.energy'));
        $this->assertSame('start', $res->json('log.0.type'));
        if ($res->json('outcome') === 'win') {
            $this->assertGreaterThan(0, $res->json('rewards.silver'));
        }
    }

    public function test_hunting_needs_energy_and_health(): void
    {
        $tired = $this->player(['energy' => 0]);
        $this->actingAsPlayer($tired)->postJson('/api/v1/hunt/search')->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'too tired'));
        $down = $this->player(['hp' => 0]);
        $this->actingAsPlayer($down)->postJson('/api/v1/hunt/search')->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'unconscious'));
    }

    public function test_a_strong_hunter_levels_up(): void
    {
        $c = $this->player(['atk' => 500, 'def' => 200, 'level' => 1, 'exp' => Balance::xpForLevel(1) - 1, 'energy' => 50, 'max_energy' => 100]);
        $this->actingAsPlayer($c)->postJson('/api/v1/hunt/search')->assertOk();
        $res = $this->postJson('/api/v1/hunt/fight')->assertOk();
        $this->assertSame('win', $res->json('outcome'));
        $this->assertSame(2, $res->json('character.level'));
        $this->assertContains('level_up', array_column($res->json('log'), 'type'));
        // A level-up tops energy up by 20% of the maximum (not a full refill), then the fight's 10 is paid.
        $this->assertSame(60, $res->json('character.energy'));
    }

    public function test_a_level_up_never_tops_energy_past_the_maximum(): void
    {
        $c = $this->player(['level' => 1, 'exp' => 0, 'energy' => 95, 'max_energy' => 100]);
        $this->app->make(CharacterService::class)->addExp($c, Balance::xpForLevel(1));
        $this->assertSame(2, $c->level);
        $this->assertSame(100, (int) $c->energy);
    }

    public function test_regeneration_applies_lazily(): void
    {
        $c = $this->player(['hp' => 10, 'energy' => 0, 'regen_at' => now()->subMinutes(5)]);
        $res = $this->actingAsPlayer($c)->getJson('/api/v1/character')->assertOk();
        $this->assertSame(15, $res->json('character.energy'));
        $this->assertGreaterThan(10, $res->json('character.hp'));
    }

    public function test_potions_come_first_in_the_bags_health_then_energy(): void
    {
        $c = $this->player();
        foreach (['potion_energy', 'potion_hp', 'potion_energy_greater', 'potion_hp_greater'] as $k) {
            $this->give($c, $k);
        }
        $keys = collect($this->actingAsPlayer($c)->getJson('/api/v1/inventory')->assertOk()->json('items'))->pluck('item.key')->all();
        $this->assertSame(['potion_hp_greater', 'potion_hp', 'potion_energy_greater', 'potion_energy'], array_slice($keys, 0, 4));
    }

    public function test_potions_restore_their_real_amounts(): void
    {
        $c = $this->player(['energy' => 0]);
        $potion = $this->give($c, 'potion_energy');
        $this->actingAsPlayer($c)->postJson("/api/v1/inventory/{$potion->id}/use")->assertOk()->assertJsonPath('character.energy', 40);
        $greater = $this->give($c, 'potion_energy_greater');
        $this->postJson("/api/v1/inventory/{$greater->id}/use")->assertOk()->assertJsonPath('character.energy', 100);

        $c->update(['hp' => 10]);
        $hp = Item::byKey('potion_hp');
        $res = $this->postJson("/api/v1/inventory/{$hp->id}/use")->assertOk();
        $max = $res->json('character.max_hp');
        $this->assertSame(min($max, 10 + (int) ceil($max * 0.35)), $res->json('character.hp'));
        $this->assertSame('consume', $res->json('log.0.type'));
    }

    public function test_equip_swap_unequip_and_requirements(): void
    {
        $c = $this->player();
        $iron = $this->give($c, 'Iron Sword');
        $this->actingAsPlayer($c)->postJson("/api/v1/inventory/{$iron->id}/use")
            ->assertUnprocessable()->assertJsonPath('message', 'You need 5 attack to use Iron Sword.');
        $c->update(['atk' => 5]);
        $this->postJson("/api/v1/inventory/{$iron->id}/use")->assertOk()->assertJsonPath('character.gear.weapon.name', 'Iron Sword');
        $this->assertSame(1, $c->fresh()->quantityOf(Item::idByKey('bronze_sword')), 'old sword back in the bag');
        $this->postJson('/api/v1/gear/unequip', ['slot' => 'weapon'])->assertOk()->assertJsonPath('character.gear.weapon', null);
        $this->postJson('/api/v1/gear/unequip', ['slot' => 'weapon'])->assertUnprocessable();
    }

    public function test_salvage_turns_gear_into_dust_but_not_potions(): void
    {
        $c = $this->player();
        $sword = $this->give($c, 'Bronze Axe', 2);
        $this->actingAsPlayer($c)->postJson("/api/v1/inventory/{$sword->id}/salvage", ['quantity' => 2])->assertOk()->assertJsonPath('dust', 4)->assertJsonPath('character.dust', 4);
        $potion = Item::byKey('potion_hp');
        $this->postJson("/api/v1/inventory/{$potion->id}/salvage")->assertUnprocessable();
    }

    public function test_batch_salvage_is_all_or_nothing(): void
    {
        $c = $this->player();
        $bronze = $this->give($c, 'Bronze Axe', 2);
        $iron = $this->give($c, 'Iron Axe');
        $this->actingAsPlayer($c)->getJson('/api/v1/inventory')->assertJsonPath('items.0.item.salvage_dust', fn ($d) => $d === null || $d > 0);
        $this->postJson('/api/v1/inventory/salvage', ['items' => [['item_id' => $bronze->id, 'quantity' => 2], ['item_id' => $iron->id]]])
            ->assertOk()->assertJsonPath('dust', 6)->assertJsonPath('salvaged', 3)->assertJsonPath('character.dust', 6);
        $this->assertSame(0, $c->fresh()->quantityOf($bronze->id) + $c->fresh()->quantityOf($iron->id));

        // A potion in the batch: nothing is salvaged, and the error names it.
        $this->give($c, 'Iron Axe');
        $potion = Item::byKey('potion_hp');
        $this->postJson('/api/v1/inventory/salvage', ['items' => [['item_id' => $iron->id], ['item_id' => $potion->id]]])
            ->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_starts_with($m, $potion->name.':'));
        $this->assertSame(1, $c->fresh()->quantityOf($iron->id));
        $this->assertSame(6, $c->fresh()->dust);
        $this->postJson('/api/v1/inventory/salvage', ['items' => []])->assertJsonValidationErrors('items');
    }

    public function test_daily_reward_once_per_day(): void
    {
        $c = $this->player();
        $this->actingAsPlayer($c)->postJson('/api/v1/character/daily')->assertOk()->assertJsonPath('reward.gold', 10)->assertJsonPath('reward.silver', 100)->assertJsonPath('character.daily_available', false);
        $this->postJson('/api/v1/character/daily')->assertUnprocessable();
    }

    public function test_training_spends_silver_and_respects_caps(): void
    {
        $c = $this->player(['silver' => 1000]);
        $this->actingAsPlayer($c)->postJson('/api/v1/training', ['stat' => 'atk'])->assertOk()->assertJsonPath('trained.value', 2)->assertJsonPath('character.silver', 1000 - 104);
        $this->postJson('/api/v1/training', ['stat' => 'atk'])->assertOk();
        $this->postJson('/api/v1/training', ['stat' => 'atk'])->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'more levels'));
        $this->postJson('/api/v1/training', ['stat' => 'bogus'])->assertJsonValidationErrors('stat');
        $this->getJson('/api/v1/training')->assertOk()->assertJsonCount(4, 'options');
    }

    public function test_every_fifth_training_level_costs_gold(): void
    {
        $c = $this->player(['level' => 20, 'atk' => 5, 'silver' => 100_000, 'gold' => 4]);
        $opt = collect($this->actingAsPlayer($c)->getJson('/api/v1/training')->assertOk()->json('options'))->firstWhere('stat', 'atk');
        $this->assertSame([5, 5, 'gold'], [$opt['level'], $opt['cost'], $opt['currency']]);
        $this->postJson('/api/v1/training', ['stat' => 'atk'])->assertUnprocessable()->assertJsonPath('message', 'You cannot afford that (5 gold).');
        $c->update(['gold' => 5]);
        $this->postJson('/api/v1/training', ['stat' => 'atk'])->assertOk()->assertJsonPath('trained.currency', 'gold')->assertJsonPath('character.gold', 0)->assertJsonPath('character.silver', 100_000);
        $this->postJson('/api/v1/training', ['stat' => 'atk'])->assertOk()->assertJsonPath('trained.currency', 'silver');
    }

    public function test_inventory_lists_items_with_quantities(): void
    {
        $c = $this->player();
        $items = $this->actingAsPlayer($c)->getJson('/api/v1/inventory')->assertOk()->json('items');
        $potion = collect($items)->firstWhere('item.key', 'potion_hp');
        $this->assertSame(3, $potion['quantity']);
        $this->assertSame(['Restores 35% of max HP'], $potion['item']['effect_lines']);
    }

    public function test_health_potions_are_always_at_the_top_of_the_inventory(): void
    {
        $c = $this->player();
        $this->give($c, 'potion_energy', 2);
        $this->give($c, 'potion_hp', 3);
        $this->give($c, 'potion_hp_greater');
        $keys = array_column(array_column($this->actingAsPlayer($c)->getJson('/api/v1/inventory')->assertOk()->json('items'), 'item'), 'key');
        $this->assertSame(['potion_hp_greater', 'potion_hp'], array_slice($keys, 0, 2));
        $this->assertGreaterThan(2, count($keys), 'the rest still follows');
    }
}
