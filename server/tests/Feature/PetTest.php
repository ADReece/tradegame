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
        $this->assertSame(10, PetService::goldFor(2, 0));
        $this->assertSame(5, PetService::goldFor(2, 30), 'half the experience, half the gold');
        $this->assertSame(0, PetService::goldFor(2, 60));
        $this->assertSame([3, 10, 2], PetService::addXp(1, 0, 60 + 90 + 10), 'levels up twice and keeps the rest');
        $this->assertSame([20, 0, 1], PetService::addXp(19, 0, 99999), 'stops at the cap');

        $pet = $this->pet();
        $this->assertGreaterThan($pet->stat('atk'), $pet->withPet(11)->stat('atk'), '+50% at level 11');
    }

    public function test_levelling_the_worn_pet_and_one_in_the_bags_for_gold(): void
    {
        $c = $this->player(['gold' => 100]);
        $pet = $this->pet();
        $this->give($c, $pet->name, 2);
        $this->actingAsPlayer($c)->postJson("/api/v1/inventory/{$pet->id}/use")->assertOk();

        $atk = $this->getJson('/api/v1/character')->json('character.atk');
        $this->postJson('/api/v1/pets/level', ['slot' => 'pet'])->assertOk()->assertJsonPath('levelled.to', 2)->assertJsonPath('levelled.gold', 10)->assertJsonPath('character.gear.pet.pet_level', 2);
        $this->assertSame(90, (int) $c->fresh()->gold);
        $this->assertGreaterThanOrEqual($atk, $this->getJson('/api/v1/character')->json('character.atk'));

        // The spare in the bags: level 1 -> 2, the copy moves to its new level.
        $this->postJson('/api/v1/pets/level', ['item_id' => $pet->id, 'plus' => 0, 'pet_level' => 1, 'pet_xp' => 0])->assertOk()->assertJsonPath('levelled.to', 2);
        $this->assertSame(2, (int) InventoryItem::where('character_id', $c->id)->where('item_id', $pet->id)->value('pet_level'));
        $view = $this->getJson('/api/v1/pets')->assertOk();
        $this->assertSame(['worn', 'bags'], array_column($view->json('pets'), 'where'));
        $this->assertSame(15, $view->json('pets.0.level_cost'), 'level 3 costs 5 x 3');

        $c->update(['gold' => 0]);
        $this->postJson('/api/v1/pets/level', ['slot' => 'pet'])->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'costs 15 gold'));
    }

    public function test_missions_take_the_pet_away_and_bring_back_loot_and_experience(): void
    {
        $c = $this->player(['level' => 20, 'silver' => 0]);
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
        $this->assertSame(144, $long['rewards']['pet_xp']);
        $this->assertSame(2, $long['pet']['pet_level'], '144 pet experience: level 2 (60) with 84 toward level 3 (90)');
        $this->assertSame(84, $long['pet']['pet_xp']);
        $this->assertGreaterThan(0, (int) $c->fresh()->silver);
        $this->assertSame(4, (int) InventoryItem::where('character_id', $c->id)->where('item_id', $pet->id)->sum('quantity'), 'all pets are home');
        $this->assertSame(0, PetMission::where('status', 'away')->count());
        $this->postJson('/api/v1/pets/missions/collect')->assertOk()->assertJsonCount(0, 'collected');
    }

    public function test_a_levelled_pet_keeps_its_level_when_auctioned(): void
    {
        $seller = $this->player(['gold' => 50, 'silver' => 10_000], 'Seller');
        $buyer = $this->player(['silver' => 10_000], 'Buyer');
        $pet = $this->pet();
        $this->give($seller, $pet->name, 1);
        $this->actingAsPlayer($seller)->postJson('/api/v1/pets/level', ['item_id' => $pet->id])->assertOk();
        $a = $this->postJson('/api/v1/auctions', ['item_id' => $pet->id, 'pet_level' => 2, 'quantity' => 1, 'starting_bid' => 10, 'buyout' => 100, 'hours' => 24])
            ->assertCreated()->assertJsonPath('auction.item.pet_level', 2);
        $this->actingAsPlayer($buyer)->postJson('/api/v1/auctions/'.$a->json('auction.id').'/buyout')->assertOk();
        $this->assertSame(2, (int) InventoryItem::where('character_id', $buyer->id)->where('item_id', $pet->id)->value('pet_level'));
    }
}
