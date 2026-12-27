<?php

namespace Tests\Feature;

use App\Models\CharacterBuff;
use App\Models\Item;
use App\Models\PetMission;
use App\Services\Game\PetService;
use Tests\TestCase;

class AlchemyTest extends TestCase
{
    public function test_reagents_and_elixirs_are_seeded(): void
    {
        foreach (config('game.alchemy.reagents') as $key => $r) {
            $this->assertSame(10, Item::byKey($key)?->slot, "$key is a reagent");
        }
        foreach (config('game.alchemy.recipes') as $key => $r) {
            $item = Item::byKey($key);
            $this->assertNotNull($item?->buff(), "$key is an elixir");
            $this->assertGreaterThan(0, $item->sellValue());
        }
    }

    public function test_brewing_takes_reagents_and_silver_and_drinking_buffs_you(): void
    {
        $c = $this->player(['level' => 10, 'silver' => 1000]);
        $base = $c->fresh()->effectiveAtk();
        $this->give($c, 'silverleaf', 6);
        $this->give($c, 'bloodmoss', 3);
        $this->actingAsPlayer($c);

        $v = $this->getJson('/api/v1/alchemy')->assertOk();
        $might = collect($v->json('recipes'))->firstWhere('key', 'elixir_might');
        $this->assertSame(1, $might['can_brew'], 'enough bloodmoss for one');

        $this->postJson('/api/v1/alchemy/brew', ['recipe' => 'elixir_might', 'quantity' => 2])->assertUnprocessable();
        $this->postJson('/api/v1/alchemy/brew', ['recipe' => 'elixir_might'])->assertOk();
        $c = $c->fresh();
        $this->assertSame(960, (int) $c->silver);
        $this->assertSame(3, $c->quantityOf(Item::idByKey('silverleaf')));
        $this->assertSame(1, $c->quantityOf(Item::idByKey('bloodmoss')));
        $elixir = Item::byKey('elixir_might');
        $this->assertSame(1, $c->quantityOf($elixir->id));

        $r = $this->postJson("/api/v1/inventory/{$elixir->id}/use")->assertOk();
        $this->assertSame((int) round($base * 1.08), $r->json('character.atk'), '+8% attack');
        $this->assertSame('Elixir of Might', $r->json('character.buffs.0.name'));
        $this->assertSame(0, $c->fresh()->quantityOf($elixir->id));

        $this->travel(61)->minutes();
        $this->assertSame($base, $c->fresh()->effectiveAtk(), 'worn off');
        $this->assertSame([], $this->getJson('/api/v1/character')->json('character.buffs') ?? $this->getJson('/api/v1/me')->json('character.buffs') ?? []);
    }

    public function test_recipes_need_the_level_and_only_three_elixirs_work_at_once(): void
    {
        $c = $this->player(['level' => 10, 'silver' => 10_000]);
        $this->give($c, 'emberroot', 3);
        $this->give($c, 'wyrm_lichen', 1);
        $this->actingAsPlayer($c)->postJson('/api/v1/alchemy/brew', ['recipe' => 'elixir_might_greater'])->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'level 30'));

        foreach (['elixir_might', 'elixir_ironbark', 'elixir_vigour', 'elixir_scholar'] as $key) {
            $this->give($c, $key, 2);
        }
        foreach (['elixir_might', 'elixir_ironbark', 'elixir_vigour'] as $key) {
            $this->postJson('/api/v1/inventory/'.Item::idByKey($key).'/use')->assertOk();
        }
        $this->postJson('/api/v1/inventory/'.Item::idByKey('elixir_scholar').'/use')->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, '3 elixirs'));
        $this->travel(30)->minutes();
        $this->postJson('/api/v1/inventory/'.Item::idByKey('elixir_might').'/use')->assertOk();
        $this->assertSame(3, CharacterBuff::where('character_id', $c->id)->active()->count());
        $this->assertTrue(CharacterBuff::where('item_id', Item::idByKey('elixir_might'))->first()->ends_at->gt(now()->addMinutes(59)), 'drinking it again restarts the clock');
    }

    public function test_pets_bring_home_herbs_but_never_expedition_reagents(): void
    {
        $c = $this->player(['level' => 70]);
        $pet = Item::where('slot', 4)->where('source', 'drop')->firstOrFail();
        $reagents = Item::where('slot', 10)->get()->keyBy('id');
        $found = [];
        for ($i = 0; $i < 30; $i++) {
            $m = new PetMission(['minutes' => 1440, 'pet_level' => 70, 'item_id' => $pet->id]);
            $m->setRelation('item', $pet);
            foreach (app(PetService::class)->rewards($c, $m)['items'] as $id => $q) {
                if (isset($reagents[$id])) {
                    $found[$reagents[$id]->key] = true;
                }
            }
        }
        $this->assertNotEmpty($found, 'pets find herbs');
        foreach (array_keys($found) as $key) {
            $this->assertEmpty(config("game.alchemy.reagents.$key.expedition_only"), "$key comes only from expeditions");
        }
    }
}
