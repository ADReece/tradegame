<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\Item;
use App\Models\PetMission;
use App\Services\Game\PetService;
use Tests\TestCase;

class PetTest extends TestCase
{
    private function pet(): Item
    {
        return Item::where('slot', 4)->where('source', 'drop')->where('atk', '>', 0)->orderBy('level_req')->firstOrFail();
    }

    public function test_the_maths(): void
    {
        $this->assertSame(60, PetService::xpFor(2));
        $this->assertSame(2, PetService::goldFor(2, 0), 'gold = the target level');
        $this->assertSame(1, PetService::goldFor(2, 30), 'half the experience, half the gold');
        $this->assertSame(0, PetService::goldFor(2, 60));
        $this->assertSame([3, 10, 2], PetService::addXp(1, 0, 60 + 90 + 10, 50), 'levels up twice and keeps the rest');
        $this->assertSame([19, 600, 0], PetService::addXp(19, 0, 99999, 19), 'never past the owner: the bar fills and waits');

        // Stats come from rarity x level, not from where the pet dropped.
        $common = Item::where('slot', 4)->where('rarity', 1)->where('level_req', '>', 80)->firstOrFail();
        $legendary = Item::where('slot', 4)->where('rarity', 5)->where('source', 'crate')->firstOrFail();
        $power = fn (Item $p) => $p->stat('atk') + $p->stat('def') + $p->stat('hp') / 4;
        $this->assertGreaterThan($power($common->withPet(30)), $power($legendary->withPet(30)), 'a legendary beats a common at the same level');
        $this->assertGreaterThan($power($legendary->withPet(1)), $power($legendary->withPet(40)));
        $this->assertEqualsWithDelta(1.38 * 92, $power($common->withPet(90)), 3, 'a common at 90 is about as strong as common pets from level 90 creatures were');
    }

    public function test_levelling_the_worn_pet_and_one_in_the_bags_for_gold(): void
    {
        $c = $this->player(['gold' => 100, 'level' => 10]);
        $pet = $this->pet();
        $this->give($c, $pet->name, 2);
        InventoryItem::where('character_id', $c->id)->where('item_id', $pet->id)->delete();
        app(\App\Services\Game\CharacterService::class)->locked($c, fn ($l) => app(\App\Services\Game\InventoryService::class)->give($l, $pet->id, 2, petLevel: 1));
        $this->actingAsPlayer($c)->postJson("/api/v1/inventory/{$pet->id}/use")->assertOk();

        $atk = $this->getJson('/api/v1/character')->json('character.atk');
        $this->postJson('/api/v1/pets/level', ['slot' => 'pet'])->assertOk()->assertJsonPath('levelled.to', 2)->assertJsonPath('levelled.gold', 2)->assertJsonPath('character.gear.pet.pet_level', 2);
        $this->assertSame(98, (int) $c->fresh()->gold);
        $this->assertGreaterThanOrEqual($atk, $this->getJson('/api/v1/character')->json('character.atk'));

        // The spare in the bags: level 1 -> 2, the copy moves to its new level.
        $this->postJson('/api/v1/pets/level', ['item_id' => $pet->id, 'plus' => 0, 'pet_level' => 1, 'pet_xp' => 0])->assertOk()->assertJsonPath('levelled.to', 2);
        $this->assertSame(2, (int) InventoryItem::where('character_id', $c->id)->where('item_id', $pet->id)->value('pet_level'));
        $view = $this->getJson('/api/v1/pets')->assertOk();
        $this->assertSame(['worn', 'bags'], array_column($view->json('pets'), 'where'));
        $this->assertSame(3, $view->json('pets.0.level_cost'), 'level 3 costs 3 gold');

        $c->update(['gold' => 0]);
        $this->postJson('/api/v1/pets/level', ['slot' => 'pet'])->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'costs 3 gold'));

        // A pet can't grow past its owner.
        $c->update(['gold' => 999]);
        \App\Models\EquippedItem::where('character_id', $c->id)->where('slot', 4)->update(['pet_level' => 10]);
        $this->postJson('/api/v1/pets/level', ['slot' => 'pet'])->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, "can't grow past your own level"));
    }

    public function test_missions_take_the_pet_away_and_bring_back_loot_and_experience(): void
    {
        $c = $this->player(['level' => 20, 'silver' => 0]);
        config(['game.pets.new_below' => 0]); // new pets arrive at exactly the owner's level here
        $pet = $this->pet();
        $this->give($c, $pet->name, 4);
        $this->actingAsPlayer($c);

        $this->postJson('/api/v1/pets/missions', ['item_id' => $pet->id, 'minutes' => 45])->assertUnprocessable();
        $sent = $this->postJson('/api/v1/pets/missions', ['item_id' => $pet->id, 'minutes' => 1440])->assertCreated();
        $this->assertSame(3, $c->fresh()->quantityOf($pet->id), 'the pet left the bags');
        $this->postJson('/api/v1/pets/missions', ['item_id' => $pet->id, 'minutes' => 30])->assertCreated();
        $this->postJson('/api/v1/pets/missions', ['item_id' => $pet->id, 'minutes' => 30])->assertCreated();
        $this->postJson('/api/v1/pets/missions', ['item_id' => $pet->id, 'minutes' => 30])->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'already have 3'));

        // Nothing is back yet.
        $this->postJson('/api/v1/pets/missions/collect')->assertOk()->assertJsonCount(0, 'collected');
        $this->assertSame('away', $this->getJson('/api/v1/pets')->json('missions.0.status'));

        $this->travel(25)->hours();
        $r = $this->postJson('/api/v1/pets/missions/collect')->assertOk()->assertJsonCount(3, 'collected');
        $long = collect($r->json('collected'))->firstWhere('id', $sent->json('mission.id'));
        $this->assertGreaterThan(0, $long['rewards']['silver']);
        $this->assertSame(288, $long['rewards']['pet_xp'], '1 per 10 minutes x owner level 20 / 10');
        $this->assertSame(20, $long['pet']['pet_level'], 'already at the owner level: it can not grow past it');
        $this->assertSame(288, $long['pet']['pet_xp'], 'the experience waits for its owner to level');
        $this->assertGreaterThan(0, (int) $c->fresh()->silver);
        $this->assertSame(4, (int) InventoryItem::where('character_id', $c->id)->where('item_id', $pet->id)->sum('quantity'), 'all pets are home');
        $this->assertSame(0, PetMission::where('status', 'away')->count());
        $this->postJson('/api/v1/pets/missions/collect')->assertOk()->assertJsonCount(0, 'collected');
    }

    public function test_a_levelled_pet_keeps_its_level_when_auctioned(): void
    {
        $seller = $this->player(['gold' => 50, 'silver' => 10_000, 'level' => 5], 'Seller');
        $buyer = $this->player(['silver' => 10_000, 'level' => 5], 'Buyer');
        $pet = $this->pet();
        app(\App\Services\Game\CharacterService::class)->locked($seller, fn ($l) => app(\App\Services\Game\InventoryService::class)->give($l, $pet->id, 1, petLevel: 1));
        $this->actingAsPlayer($seller)->postJson('/api/v1/pets/level', ['item_id' => $pet->id])->assertOk();
        $a = $this->postJson('/api/v1/auctions', ['item_id' => $pet->id, 'pet_level' => 2, 'quantity' => 1, 'starting_bid' => 10, 'buyout' => 100, 'hours' => 24])
            ->assertCreated()->assertJsonPath('auction.item.pet_level', 2);
        $this->actingAsPlayer($buyer)->postJson('/api/v1/auctions/'.$a->json('auction.id').'/buyout')->assertOk();
        $this->assertSame(2, (int) InventoryItem::where('character_id', $buyer->id)->where('item_id', $pet->id)->value('pet_level'));
    }

    public function test_new_pets_arrive_near_your_level_and_must_not_be_above_you_to_wear(): void
    {
        $c = $this->player(['level' => 40]);
        $pet = $this->pet();
        $this->give($c, $pet->name, 3);
        foreach (InventoryItem::where('character_id', $c->id)->where('item_id', $pet->id)->get() as $r) {
            $this->assertGreaterThanOrEqual(35, $r->pet_level);
            $this->assertLessThanOrEqual(40, $r->pet_level);
        }
        $this->assertSame(3, (int) InventoryItem::where('character_id', $c->id)->where('item_id', $pet->id)->sum('quantity'));

        // A level 60 pet (bought, say) can't be worn at level 40; a lower one is picked if you have it.
        app(\App\Services\Game\CharacterService::class)->locked($c, fn ($l) => app(\App\Services\Game\InventoryService::class)->give($l, $pet->id, 1, petLevel: 60));
        $this->actingAsPlayer($c)->postJson("/api/v1/inventory/{$pet->id}/use")->assertOk();
        $this->assertLessThanOrEqual(40, $c->fresh()->equipped()->where('slot', 4)->value('pet_level'));
        $this->postJson("/api/v1/inventory/{$pet->id}/use", ['plus' => 0, 'pet_level' => 60, 'pet_xp' => 0])->assertUnprocessable()
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'up to your own level'));
        $this->assertSame(60, $this->getJson('/api/v1/inventory')->json('items') ? collect($this->getJson('/api/v1/inventory')->json('items'))->firstWhere('pet_level', 60)['item']['level_req'] : null, 'shown as needing level 60');
    }

    public function test_the_worn_pet_learns_from_your_hunts(): void
    {
        $c = $this->player(['level' => 10, 'atk' => 500, 'def' => 300]);
        $pet = $this->pet();
        app(\App\Services\Game\CharacterService::class)->locked($c, fn ($l) => app(\App\Services\Game\InventoryService::class)->give($l, $pet->id, 1, petLevel: 3));
        $this->actingAsPlayer($c)->postJson("/api/v1/inventory/{$pet->id}/use")->assertOk();
        $this->face($c->fresh(), \App\Models\Enemy::where('is_boss', false)->orderBy('level')->first());
        $win = $this->postJson('/api/v1/hunt/fight')->assertOk()->assertJsonPath('outcome', 'win');
        $expected = (int) round($win->json('rewards.xp') * 0.1);
        $this->assertSame($expected, (int) $c->fresh()->equipped()->where('slot', 4)->value('pet_xp'));
        $this->assertContains('pet', array_column($win->json('log'), 'type'));
    }

    public function test_existing_pets_are_brought_to_their_owners_level_without_losing_any(): void
    {
        $c = $this->player(['level' => 30]);
        $pet = $this->pet();
        $inv = app(\App\Services\Game\InventoryService::class);
        app(\App\Services\Game\CharacterService::class)->locked($c, function ($l) use ($inv, $pet) {
            $inv->give($l, $pet->id, 2, petLevel: 1);
            $inv->give($l, $pet->id, 1, petLevel: 4, petXp: 7);
            $inv->give($l, $pet->id, 1, bound: true, petLevel: 2);
        });
        (require database_path('migrations/2026_12_14_000100_pets_at_owner_level.php'))->up();
        $rows = InventoryItem::where('character_id', $c->id)->where('item_id', $pet->id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame(4, (int) $rows[0]->quantity);
        $this->assertSame(1, (int) $rows[0]->bound_quantity);
        $this->assertSame(30, (int) $rows[0]->pet_level);
    }

    public function test_levelled_pets_can_be_sold_to_the_merchant(): void
    {
        $c = $this->player(['level' => 30, 'silver' => 0]);
        $pet = $this->pet();
        $give = fn (int $level, int $qty = 1) => app(\App\Services\Game\CharacterService::class)->locked($c, fn ($l) => app(\App\Services\Game\InventoryService::class)->give($l, $pet->id, $qty, petLevel: $level));
        $give(28);
        $give(25, 2);
        $each = $pet->sellValue();
        $this->assertNotNull($each);
        $this->actingAsPlayer($c);

        // Naming the copy sells exactly that one.
        $this->postJson('/api/v1/merchant/sell', ['item_id' => $pet->id, 'plus' => 0, 'pet_level' => 28, 'pet_xp' => 0])->assertOk()->assertJsonPath('sold.silver_earned', $each);
        $this->assertSame(0, (int) \App\Models\InventoryItem::where('character_id', $c->id)->where('item_id', $pet->id)->where('pet_level', 28)->sum('quantity'));

        // Without one (Discord, old clients), the merchant takes the lowest-level copy rather than refusing.
        $this->postJson('/api/v1/merchant/sell', ['item_id' => $pet->id])->assertOk();
        $this->assertSame(1, (int) \App\Models\InventoryItem::where('character_id', $c->id)->where('item_id', $pet->id)->where('pet_level', 25)->value('quantity'));
        $this->assertSame(2 * $each, (int) $c->fresh()->silver);
    }
}
