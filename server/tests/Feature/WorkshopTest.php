<?php

namespace Tests\Feature;

use App\Game\Balance;
use App\Game\Rng;
use App\Models\ChatMessage;
use App\Models\EquippedItem;
use App\Models\Item;
use Tests\TestCase;

class WorkshopTest extends TestCase
{
    private ?object $dice = null;

    /** Every dice roll comes up $roll (1-100) from now on. */
    private function roll(int $roll): void
    {
        if (! $this->dice) {
            $this->dice = new class implements Rng
            {
                public int $roll = 50;
                public function int(int $min, int $max): int { return max($min, min($max, $this->roll)); }
                public function float(): float { return 0.5; }
                public function pick(array $items): mixed { return array_values($items)[0]; }
            };
            $this->app->instance(Rng::class, $this->dice);
            $this->app->forgetInstance(Balance::class);
        }
        $this->dice->roll = $roll;
    }

    private function weapon(int $plus = 0): EquippedItem
    {
        return EquippedItem::where('slot', 1)->latest('id')->firstOrFail();
    }

    public function test_upgrading_worn_gear_costs_the_target_level_in_gold_and_raises_its_stats(): void
    {
        $c = $this->player(['gold' => 6]);
        $this->roll(1);
        $before = $this->actingAsPlayer($c)->getJson('/api/v1/character')->json('character.atk');
        $view = $this->getJson('/api/v1/workshop')->assertOk()->json('items.0');
        $this->assertSame(['worn', 'weapon', 0, 1], [$view['where'], $view['slot'], $view['plus'], $view['cost']]);
        $this->assertSame(95, $view['odds']['great'] + $view['odds']['success']);

        $r = $this->postJson('/api/v1/workshop/upgrade', ['slot' => 'weapon'])->assertOk();
        // A roll of 1 is a dramatic success: +2 for the price of +1.
        $this->assertSame(['great', 0, 2, 1], [$r->json('upgrade.outcome'), $r->json('upgrade.from'), $r->json('upgrade.to'), $r->json('upgrade.gold')]);
        $this->assertSame(5, $r->json('character.gold'));
        $this->assertSame(2, $r->json('character.gear.weapon.plus'));
        $this->assertGreaterThan($before, $r->json('character.atk'));

        $this->roll(50);
        $r = $this->postJson('/api/v1/workshop/upgrade', ['slot' => 'weapon'])->assertOk();
        $this->assertSame(['success', 3, 3], [$r->json('upgrade.outcome'), $r->json('upgrade.to'), $r->json('upgrade.gold')]);
        $this->assertSame(2, $r->json('character.gold'));
        $this->postJson('/api/v1/workshop/upgrade', ['slot' => 'weapon'])->assertUnprocessable()->assertJsonPath('message', 'Upgrading to +4 costs 4 gold. You have 2.');
    }

    public function test_failing_keeps_the_level_until_plus_ten_then_knocks_it_down(): void
    {
        $c = $this->player(['gold' => 100]);
        $this->roll(100);
        $this->weapon()->update(['plus' => 5]);
        $r = $this->actingAsPlayer($c)->postJson('/api/v1/workshop/upgrade', ['slot' => 'weapon'])->assertOk();
        $this->assertSame(['fail', 5, 6], [$r->json('upgrade.outcome'), $r->json('upgrade.to'), $r->json('upgrade.gold')]);

        $this->weapon()->update(['plus' => 12]);
        $r = $this->postJson('/api/v1/workshop/upgrade', ['slot' => 'weapon'])->assertOk();
        $this->assertSame(['broke', 11, 13], [$r->json('upgrade.outcome'), $r->json('upgrade.to'), $r->json('upgrade.gold')]);
        $this->assertSame(11, $this->weapon()->plus);

        $this->weapon()->update(['plus' => 15]);
        $this->postJson('/api/v1/workshop/upgrade', ['slot' => 'weapon'])->assertUnprocessable();
    }

    public function test_upgraded_copies_in_the_bags_are_bound_and_kept_apart(): void
    {
        $c = $this->player(['gold' => 50, 'atk' => 50]);
        $sword = Item::byKey('bronze_sword') ?? Item::where('slot', 1)->where('source', 'drop')->orderBy('level_req')->first();
        $this->give($c, $sword->key ?? $sword->name, 2);
        $this->roll(50);
        $this->actingAsPlayer($c)->postJson('/api/v1/workshop/upgrade', ['item_id' => $sword->id, 'plus' => 0])->assertOk()->assertJsonPath('upgrade.to', 1);

        $rows = collect($this->getJson('/api/v1/inventory')->json('items'))->where('item.id', $sword->id)->keyBy('plus');
        $this->assertSame(1, $rows[1]['quantity']);
        $this->assertSame(0, $rows[1]['tradeable'], 'upgraded copies are bound');
        $this->assertSame(1, $rows[1]['item']['plus']);
        $this->assertGreaterThan($rows[0]['item']['atk'], $rows[1]['item']['atk']);

        // The +0 copy can still be sold; with only the +1 left, the merchant refuses.
        $this->postJson('/api/v1/merchant/sell', ['item_id' => $sword->id])->assertOk();
        $this->postJson('/api/v1/merchant/sell', ['item_id' => $sword->id])->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'Upgraded items are bound'));

        // Wearing it picks the best copy, and taking it off keeps the +1.
        $this->postJson("/api/v1/inventory/{$sword->id}/use")->assertOk()->assertJsonPath('character.gear.weapon.plus', 1);
        $this->postJson('/api/v1/gear/unequip', ['slot' => 'weapon'])->assertOk();
        $this->assertSame(1, collect($this->getJson('/api/v1/inventory')->json('items'))->where('item.id', $sword->id)->first()['plus']);
    }

    public function test_reaching_plus_ten_is_announced_with_the_item_linked(): void
    {
        $c = $this->player(['gold' => 50], 'smith');
        $this->roll(1);
        $this->weapon()->update(['plus' => 9]);
        $this->actingAsPlayer($c)->postJson('/api/v1/workshop/upgrade', ['slot' => 'weapon'])->assertOk()->assertJsonPath('upgrade.to', 11);
        $msg = ChatMessage::whereNull('recipient_id')->latest('id')->first();
        $this->assertStringContainsString('smith upgraded their', $msg->body);
        $this->assertStringContainsString('+11 in one dramatic strike', $msg->body);
        $this->assertSame($this->weapon()->item_id, $msg->item_id);
    }

    public function test_two_trinkets_can_be_worn(): void
    {
        $c = $this->player();
        // Lucky Rabbit's Foot (+2% loot), Tarnished Locket (+4% silver), Faded Map (+3% xp): all level 1.
        [$ring, $other, $third] = Item::where('slot', 6)->where('level_req', '<=', 1)->whereIn('name', ["Lucky Rabbit's Foot", 'Tarnished Locket', 'Faded Map'])->orderByRaw("CASE name WHEN 'Lucky Rabbit''s Foot' THEN 1 WHEN 'Tarnished Locket' THEN 2 ELSE 3 END")->get()->all();
        foreach ([$ring, $other, $third] as $t) {
            $this->give($c, $t->name);
        }
        $this->actingAsPlayer($c)->postJson("/api/v1/inventory/{$ring->id}/use")->assertOk()->assertJsonPath('character.gear.trinket.id', $ring->id);
        $r = $this->postJson("/api/v1/inventory/{$other->id}/use");
        $this->assertSame(200, $r->status(), (string) $r->json('message'));
        $this->assertSame([$ring->id, $other->id], [$r->json('character.gear.trinket.id'), $r->json('character.gear.trinket2.id')]);
        $this->assertSame([2, 4], [$r->json('character.effects.loot_pct'), $r->json('character.effects.silver_pct')], 'both trinkets count');

        // Both full: replace the one you pick.
        $r = $this->postJson("/api/v1/inventory/{$third->id}/use", ['slot' => 'trinket2']);
        $this->assertSame(200, $r->status(), (string) $r->json('message'));
        $this->assertSame([$ring->id, $third->id], [$r->json('character.gear.trinket.id'), $r->json('character.gear.trinket2.id')]);
        $this->postJson('/api/v1/gear/unequip', ['slot' => 'trinket2'])->assertOk()->assertJsonPath('character.gear.trinket2', null);
        $this->postJson('/api/v1/workshop/upgrade', ['slot' => 'trinket'])->assertUnprocessable(); // no gold
    }
}
