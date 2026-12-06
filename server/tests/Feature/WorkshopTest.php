<?php

namespace Tests\Feature;

use App\Game\Balance;
use App\Game\Rng;
use App\Models\ChatMessage;
use App\Models\EquippedItem;
use App\Models\Item;
use App\Services\Game\WorkshopService;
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

                public function int(int $min, int $max): int
                {
                    return max($min, min($max, $this->roll));
                }

                public function float(): float
                {
                    return 0.5;
                }

                public function pick(array $items): mixed
                {
                    return array_values($items)[0];
                }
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

    public function test_upgrading_worn_gear_costs_gold_and_raises_its_stats(): void
    {
        $c = $this->player(['gold' => 9]);
        $this->roll(1);
        $before = $this->actingAsPlayer($c)->getJson('/api/v1/character')->json('character.atk');
        $view = $this->getJson('/api/v1/workshop')->assertOk()->json('items.0');
        $this->assertSame(['worn', 'weapon', 0, 2], [$view['where'], $view['slot'], $view['plus'], $view['cost']]);
        $this->assertSame(95, $view['odds']['great'] + $view['odds']['success']);

        $r = $this->postJson('/api/v1/workshop/upgrade', ['slot' => 'weapon'])->assertOk();
        // A roll of 1 is a dramatic success: +2 for the price of +1.
        $this->assertSame(['great', 0, 2, 2], [$r->json('upgrade.outcome'), $r->json('upgrade.from'), $r->json('upgrade.to'), $r->json('upgrade.gold')]);
        $this->assertSame(7, $r->json('character.gold'));
        $this->assertSame(2, $r->json('character.gear.weapon.plus'));
        $this->assertGreaterThan($before, $r->json('character.atk'));
        // The tooltip can show the +0 stats beside the upgraded ones.
        $base = (int) $this->weapon()->item->atk;
        $this->assertSame($base, $r->json('character.gear.weapon.base.atk'));
        $this->assertGreaterThan($base, $r->json('character.gear.weapon.atk'));

        $this->roll(50);
        $r = $this->postJson('/api/v1/workshop/upgrade', ['slot' => 'weapon'])->assertOk();
        $this->assertSame(['success', 3, 5], [$r->json('upgrade.outcome'), $r->json('upgrade.to'), $r->json('upgrade.gold')]);
        $this->assertSame(2, $r->json('character.gold'));
        $this->postJson('/api/v1/workshop/upgrade', ['slot' => 'weapon'])->assertUnprocessable()->assertJsonPath('message', 'Upgrading to +4 costs 6 gold. You have 2.');
    }

    public function test_costs_rise_steeply_from_plus_six_and_with_rarity(): void
    {
        $this->assertSame(198, app(WorkshopService::class)->cost(15, 4), 'no float rounding up');
        $w = app(WorkshopService::class);
        // ceil(target x gold per level for its band x rarity multiplier)
        $this->assertSame([2, 3, 8], [$w->cost(1, 1), $w->cost(2, 1), $w->cost(5, 1)]);
        $this->assertSame([24, 40, 66, 90], [$w->cost(6, 1), $w->cost(10, 1), $w->cost(11, 1), $w->cost(15, 1)]);
        $this->assertSame([5, 23, 72, 120, 270], [$w->cost(1, 5), $w->cost(5, 5), $w->cost(6, 5), $w->cost(10, 5), $w->cost(15, 5)]);
        $this->assertGreaterThan($w->cost(5, 1) * 2, $w->cost(6, 1), '+6 costs far more than +5');

        $c = $this->player(['gold' => 1000, 'level' => 70]);
        $legendary = Item::where('slot', 1)->where('rarity', 5)->where('source', 'drop')->orderBy('level_req')->firstOrFail();
        $this->give($c, $legendary->name);
        $row = collect($this->actingAsPlayer($c)->getJson('/api/v1/workshop')->assertOk()->json('items'))->firstWhere('item.id', $legendary->id);
        $this->assertSame($w->cost(1, 5), $row['cost']);
    }

    public function test_failing_keeps_the_level_until_plus_ten_then_knocks_it_down(): void
    {
        $c = $this->player(['gold' => 200]);
        $this->roll(100);
        $this->weapon()->update(['plus' => 5]);
        $r = $this->actingAsPlayer($c)->postJson('/api/v1/workshop/upgrade', ['slot' => 'weapon'])->assertOk();
        $this->assertSame(['fail', 5, 24], [$r->json('upgrade.outcome'), $r->json('upgrade.to'), $r->json('upgrade.gold')]);

        $this->weapon()->update(['plus' => 12]);
        $r = $this->postJson('/api/v1/workshop/upgrade', ['slot' => 'weapon'])->assertOk();
        $this->assertSame(['broke', 11, 78], [$r->json('upgrade.outcome'), $r->json('upgrade.to'), $r->json('upgrade.gold')]);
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
        $this->postJson('/api/v1/merchant/sell', ['item_id' => $sword->id])->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'Upgraded weapons, shields and armour are bound'));

        // Wearing it picks the best copy, and taking it off keeps the +1.
        $this->postJson("/api/v1/inventory/{$sword->id}/use")->assertOk()->assertJsonPath('character.gear.weapon.plus', 1);
        $this->postJson('/api/v1/gear/unequip', ['slot' => 'weapon'])->assertOk();
        $this->assertSame(1, collect($this->getJson('/api/v1/inventory')->json('items'))->where('item.id', $sword->id)->first()['plus']);
    }

    public function test_plus_ten_and_fifteen_are_each_announced_once_with_the_gold_spent(): void
    {
        $c = $this->player(['gold' => 100000], 'smith');
        $announcements = fn () => ChatMessage::whereNull('recipient_id')->where('body', 'like', '%upgraded their%')->pluck('body');
        $spent = 0;
        $press = function (int $roll) use ($c, &$spent) {
            $this->roll($roll);
            $r = $this->actingAsPlayer($c)->postJson('/api/v1/workshop/upgrade', ['slot' => 'weapon'])->assertOk()->json('upgrade');
            $spent += $r['gold'];
            $this->assertSame($spent, $r['gold_spent'], 'running total includes every attempt');

            return $r;
        };

        $this->weapon()->update(['plus' => 8]);
        $press(100); // fail at +8: costs gold, no announcement
        $this->assertSame(9, $press(5)['to']);
        $this->assertCount(0, $announcements());

        $this->assertSame(10, $press(5)['to']);
        $this->assertCount(1, $announcements());
        $this->assertStringContainsString(number_format($spent).' gold spent upgrading it so far', $announcements()->last());

        // Breaking back to +9 and climbing to +10, +11 again stays quiet.
        $this->assertSame(9, $press(100)['to']);
        $this->assertSame(10, $press(5)['to']);
        $this->assertSame(11, $press(5)['to']);
        $this->assertCount(1, $announcements());

        // Gear already past +10 before milestones were tracked isn't announced for +11.
        $this->weapon()->update(['plus' => 14]);
        $this->assertSame(15, $press(5)['to']);
        $this->assertCount(2, $announcements());
        $this->assertStringContainsString('+15', $announcements()->last());
        $this->assertStringContainsString(number_format($spent).' gold spent', $announcements()->last());
    }

    public function test_upgrades_that_cross_no_milestone_are_not_announced(): void
    {
        $c = $this->player(['gold' => 100000], 'smith');
        $this->weapon()->update(['plus' => 10]);
        $this->roll(5);
        $this->actingAsPlayer($c)->postJson('/api/v1/workshop/upgrade', ['slot' => 'weapon'])->assertOk()->assertJsonPath('upgrade.to', 11);
        $this->assertFalse(ChatMessage::whereNull('recipient_id')->where('body', 'like', '%upgraded their%')->exists());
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
        $this->assertStringContainsString('gold spent upgrading it so far', $msg->body);
        $this->assertSame($this->weapon()->item_id, $msg->item_id);

        // The message links the upgraded copy (its +11 stats), the player, and nothing else.
        $row = collect($this->getJson('/api/v1/chat')->assertOk()->json('messages'))->firstWhere('id', $msg->id);
        $item = collect($row['links'])->firstWhere('type', 'item');
        $this->assertSame(11, $item['item']['plus']);
        $this->assertStringContainsString($item['text'], $row['text']);
        $this->assertSame($item['item']['name'].' +11', $item['text']);
        $base = Item::find($msg->item_id);
        $this->assertGreaterThan((int) $base->atk, $item['item']['atk'], 'tooltip stats include the +11');
        $this->assertSame(['type' => 'player', 'text' => 'smith', 'player' => ['name' => 'smith', 'level' => $c->level, 'is_bot' => false]], collect($row['links'])->firstWhere('type', 'player'));
        $this->assertSame($item['item'], $row['item'], 'older clients get the upgraded copy too');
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

    public function test_upgraded_pets_and_trinkets_can_be_auctioned_and_traded(): void
    {
        $seller = $this->player(['gold' => 50, 'silver' => 10_000], 'Seller');
        $buyer = $this->player(['silver' => 100_000], 'Buyer');
        $pet = Item::where('slot', 4)->where('source', 'drop')->orderBy('level_req')->firstOrFail();
        $this->give($seller, $pet->name, 2);
        $this->roll(50);
        $this->actingAsPlayer($seller)->postJson('/api/v1/workshop/upgrade', ['item_id' => $pet->id, 'plus' => 0])->assertOk()->assertJsonPath('upgrade.to', 1);
        $this->postJson('/api/v1/workshop/upgrade', ['item_id' => $pet->id, 'plus' => 0])->assertOk()->assertJsonPath('upgrade.to', 1);
        $rows = collect($this->getJson('/api/v1/inventory')->json('items'))->where('item.id', $pet->id)->keyBy('plus');
        $this->assertSame(2, $rows[1]['tradeable'], 'upgraded pets are not bound');

        // Auction one +1 copy: the buyer gets it at +1.
        $a = $this->postJson('/api/v1/auctions', ['item_id' => $pet->id, 'plus' => 1, 'quantity' => 1, 'starting_bid' => 10, 'buyout' => 100, 'hours' => 24])->assertCreated()->assertJsonPath('auction.item.plus', 1);
        $this->actingAsPlayer($buyer)->postJson('/api/v1/auctions/'.$a->json('auction.id').'/buyout')->assertOk();
        $this->postJson('/api/v1/notifications/collect')->assertOk();
        $this->assertSame(1, (int) $buyer->inventory()->where('item_id', $pet->id)->where('plus', 1)->value('quantity'));

        // Trade the other +1 copy directly.
        $offer = $this->actingAsPlayer($seller)->postJson('/api/v1/trades', ['to' => 'Buyer', 'give' => [['item_id' => $pet->id, 'plus' => 1, 'quantity' => 1]], 'want_silver' => 5])->assertCreated()->assertJsonPath('offer.give.items.0.item.plus', 1);
        $this->actingAsPlayer($buyer)->postJson('/api/v1/trades/'.$offer->json('offer.id').'/accept')->assertOk();
        $this->assertSame(2, (int) $buyer->inventory()->where('item_id', $pet->id)->where('plus', 1)->value('quantity'));
        $this->assertSame(0, (int) $seller->inventory()->where('item_id', $pet->id)->count());
    }

    public function test_upgraded_weapons_still_cannot_be_auctioned(): void
    {
        $c = $this->player(['gold' => 50, 'silver' => 10_000]);
        $sword = Item::where('slot', 1)->where('source', 'drop')->orderBy('level_req')->firstOrFail();
        $this->give($c, $sword->name, 1);
        $this->roll(50);
        $this->actingAsPlayer($c)->postJson('/api/v1/workshop/upgrade', ['item_id' => $sword->id, 'plus' => 0])->assertOk();
        $this->postJson('/api/v1/auctions', ['item_id' => $sword->id, 'plus' => 1, 'quantity' => 1, 'starting_bid' => 10, 'buyout' => 100, 'hours' => 24])
            ->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'bound'));
    }

    public function test_no_item_gives_more_than_fifteen_percent_experience_even_at_plus_fifteen(): void
    {
        $best = 0;
        foreach (Item::whereIn('slot', [4, 6])->get() as $item) {
            $best = max($best, $item->withPlus(15)->gearEffects()['xp_pct'] ?? 0);
        }
        $this->assertGreaterThan(0, $best);
        $this->assertLessThanOrEqual(15, $best);

        $huge = Item::whereIn('slot', [4, 6])->firstOrFail();
        $huge->effects = ['xp_pct' => 40];
        $this->assertSame(15, $huge->withPlus(15)->gearEffects()['xp_pct'], 'the cap holds whatever the base value');
    }
}
