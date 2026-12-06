<?php

namespace Tests\Feature;

use App\Game\Balance;
use App\Game\RandomRng;
use App\Game\Rng;
use App\Models\Character;
use App\Models\ChatMessage;
use App\Models\EquippedItem;
use App\Models\InventoryItem;
use App\Models\Item;
use App\Services\Game\WorkshopService;
use Tests\TestCase;

class ReforgeTest extends TestCase
{
    private ?object $dice = null;

    /**
     * Every int roll comes up $roll from now on (a suffix roll is 1-1000:
     * Common up to 500, then 770, 910, 975, 995, Mythic above). pick() takes
     * the first suffix of the rolled rarity in config order.
     */
    private function roll(int $roll): void
    {
        if (! $this->dice) {
            $this->dice = new class implements Rng
            {
                public int $roll = 1;
                public function int(int $min, int $max): int { return max($min, min($max, $this->roll)); }
                public function float(): float { return 0.5; }
                public function pick(array $items): mixed { return array_values($items)[0]; }
            };
            $this->app->instance(Rng::class, $this->dice);
            $this->app->forgetInstance(Balance::class);
            $this->app->forgetInstance(WorkshopService::class);
        }
        $this->dice->roll = $roll;
    }

    private function weapon(Character $c): EquippedItem
    {
        return EquippedItem::where('character_id', $c->id)->where('slot', 1)->firstOrFail();
    }

    public function test_the_roll_picks_a_rarity_by_the_configured_odds(): void
    {
        $this->roll(1);
        $w = app(WorkshopService::class);
        $rarityOf = fn () => config('game.reforge.suffixes.'.$w->rollSuffix().'.rarity');
        foreach ([1 => 1, 500 => 1, 501 => 2, 770 => 2, 771 => 3, 910 => 3, 911 => 4, 975 => 4, 976 => 5, 995 => 5, 996 => 6, 1000 => 6] as $roll => $rarity) {
            $this->dice->roll = $roll;
            $this->assertSame($rarity, $rarityOf(), "roll $roll");
        }

        // With real dice, rarer suffixes come up less often, roughly as configured.
        $this->app->instance(Rng::class, new RandomRng);
        $this->app->forgetInstance(Balance::class);
        $this->app->forgetInstance(WorkshopService::class);
        $w = app(WorkshopService::class);
        $counts = array_fill(1, 6, 0);
        for ($i = 0; $i < 20000; $i++) {
            $counts[config('game.reforge.suffixes.'.$w->rollSuffix().'.rarity')]++;
        }
        $this->assertEqualsWithDelta(50, $counts[1] / 200, 3);
        $this->assertEqualsWithDelta(27, $counts[2] / 200, 3);
        $this->assertGreaterThan($counts[3], $counts[2]);
        $this->assertGreaterThan($counts[4], $counts[3]);
        $this->assertGreaterThan($counts[5], $counts[4]);
        $this->assertLessThan(1.5, $counts[6] / 200);
    }

    public function test_the_suffix_table_spans_every_rarity_with_bigger_bonuses_when_rarer(): void
    {
        $byRarity = collect(config('game.reforge.suffixes'))->groupBy('rarity');
        $this->assertSame([1, 2, 3, 4, 5, 6], $byRarity->keys()->sort()->values()->all());
        $this->assertGreaterThanOrEqual(20, count(config('game.reforge.suffixes')));
        foreach (config('game.reforge.suffixes') as $key => $def) {
            $this->assertNotEmpty(($def['stats'] ?? []) + ($def['effects'] ?? []), $key);
            $this->assertEmpty(array_diff_key($def['effects'] ?? [], config('game.effects')), "$key uses an unknown effect");
        }
        // The same stat weight is worth more on a rarer suffix.
        $power = config('game.reforge.stat_power');
        $this->assertSame($power, collect($power)->sort()->all());
    }

    public function test_reforging_worn_gear_charges_gold_and_adds_the_suffix_to_combat_stats(): void
    {
        $c = $this->player(['silver' => 10_000, 'dust' => 100, 'gold' => 100]);
        $sword = $this->weapon($c)->item;
        $cost = app(WorkshopService::class)->reforgeCost($sword);
        $this->assertSame(['gold' => 1], $cost); // a Common

        $before = $this->actingAsPlayer($c)->getJson('/api/v1/character')->json('character');
        $view = $this->getJson('/api/v1/workshop')->assertOk()->json();
        $this->assertSame($cost, $view['items'][0]['reforge_cost']);
        $this->assertCount(count(config('game.reforge.suffixes')), $view['reforge']['suffixes']);
        $this->assertEqualsWithDelta(100, array_sum($view['reforge']['odds']), 0.01);

        // Mythic: the first is "of the Void" (attack, crit and lifesteal).
        $this->roll(1000);
        $r = $this->postJson('/api/v1/workshop/reforge', ['slot' => 'weapon'])->assertOk();
        $this->assertSame([null, 'void'], [$r->json('reforge.from'), $r->json('reforge.to')]);
        $this->assertSame(99, $r->json('character.gold'));
        $this->assertSame(10_000, $r->json('character.silver'));
        $this->assertSame(100, $r->json('character.dust'));
        $this->assertSame('void', $this->weapon($c)->suffix);
        $this->assertSame('Bronze Sword of the Void', $r->json('character.gear.weapon.display_name'));
        $this->assertSame(6, $r->json('character.gear.weapon.suffix.rarity'));
        // +1 attack (1.2 x level 1 x 0.55, at least 1), 5% crit, 3% lifesteal.
        $this->assertSame($before['atk'] + 1, $r->json('character.atk'));
        $this->assertSame(($before['effects']['crit_pct'] ?? 0) + 5, $r->json('character.effects.crit_pct'));
        $this->assertSame(5, $c->fresh()->combatant()->effect('crit_pct') - ($before['effects']['crit_pct'] ?? 0));
        $this->assertSame(1, ChatMessage::where('body', 'like', '%reforged their Bronze Sword of the Void%')->count());

        // Reforging again replaces it: Common "of the Bear" (HP: 3 x level 1 x 0.10, at least 1), and the crit is gone.
        $this->roll(1);
        $r = $this->postJson('/api/v1/workshop/reforge', ['slot' => 'weapon'])->assertOk();
        $this->assertSame(['void', 'bear'], [$r->json('reforge.from'), $r->json('reforge.to')]);
        $this->assertSame($before['atk'], $r->json('character.atk'));
        $this->assertSame($before['effects']['crit_pct'] ?? null, $r->json('character.effects.crit_pct'));
        $this->assertSame($before['max_hp'] + 1, $r->json('character.max_hp'));
        $this->assertSame(1, EquippedItem::where('character_id', $c->id)->where('slot', 1)->count());
        $this->assertSame(98, $c->fresh()->gold);
    }

    public function test_suffix_stats_scale_with_item_level_and_effects_respect_caps(): void
    {
        $iron = Item::where('name', 'Iron Sword')->firstOrFail(); // level 5
        $this->assertSame((int) round(1 * 5 * 0.55), $iron->withSuffix('void')->suffixStat('atk'));
        $this->assertSame($iron->stat('atk') + 3, $iron->withSuffix('void')->stat('atk'));
        $this->assertSame(['crit_pct' => 5, 'lifesteal_pct' => 3], $iron->withSuffix('void')->gearEffects());
        // An upgraded copy keeps its suffix and both bonuses add up.
        $this->assertSame($iron->withPlus(3)->stat('atk') + 3, $iron->withPlus(3)->withSuffix('void')->stat('atk'));

        // An item already at the per-item cap gains nothing past it.
        $capped = $iron->replicate()->forceFill(['effects' => ['xp_pct' => 15, 'thorns_pct' => 24]]);
        $fx = $capped->withSuffix('owl')->gearEffects();
        $this->assertSame(15, $fx['xp_pct']);
        $this->assertSame(25, $capped->withSuffix('hedgehog')->gearEffects()['thorns_pct']);

        // Unknown suffixes are ignored rather than trusted.
        $this->assertSame('', $iron->withSuffix('nonsense')->suffix);
        $this->assertSame('Iron Sword', $iron->withSuffix('nonsense')->displayName());
    }

    public function test_cost_is_charged_and_refused_when_short(): void
    {
        $c = $this->player(['silver' => 10_000, 'dust' => 100, 'gold' => 0]);
        $this->roll(1);
        $this->actingAsPlayer($c)->postJson('/api/v1/workshop/reforge', ['slot' => 'weapon'])->assertUnprocessable()
            ->assertJsonPath('message', 'Reforging Bronze Sword costs 1 gold. You have 0 gold.');
        $this->assertSame('', $this->weapon($c)->suffix);
        $this->assertSame([10_000, 100, 0], [$c->fresh()->silver, $c->fresh()->dust, $c->fresh()->gold]);

        // A fixed price by rarity, whatever the item's level.
        $w = app(WorkshopService::class);
        $this->assertSame($w->reforgeCost(Item::where('name', 'Iron Sword')->first()), $w->reforgeCost(Item::where('name', 'Eternal Sword')->first()));
        foreach ([1, 3, 4, 5, 6] as $rarity) {
            $item = Item::where('slot', 1)->where('rarity', $rarity)->where('source', 'drop')->orderByDesc('level_req')->firstOrFail();
            $this->assertSame(['gold' => config("game.reforge.gold.$rarity")], $w->reforgeCost($item));
        }
        $this->assertLessThan(config('game.reforge.gold.5'), config('game.reforge.gold.1'));
    }

    public function test_only_your_own_weapons_shields_and_armour_can_be_reforged(): void
    {
        $c = $this->player(['silver' => 10_000, 'dust' => 1000, 'gold' => 100]);
        $other = $this->player(['silver' => 10_000, 'dust' => 1000, 'gold' => 100]);
        $iron = $this->give($other, 'Iron Sword');
        $this->roll(1);
        $this->actingAsPlayer($c)->postJson('/api/v1/workshop/reforge', ['item_id' => $iron->id])->assertUnprocessable()->assertJsonPath('message', 'You do not have that item.');
        $this->postJson('/api/v1/workshop/reforge', ['slot' => 'pet'])->assertUnprocessable();
        $this->postJson('/api/v1/workshop/reforge', ['slot' => 'trinket'])->assertUnprocessable();
        // A plain copy can't be passed off as a reforged one.
        $mine = $this->give($c, 'Iron Sword');
        $this->postJson('/api/v1/workshop/reforge', ['item_id' => $mine->id, 'suffix' => 'void'])->assertUnprocessable()->assertJsonPath('message', 'You do not have that item.');
        $pet = Item::where('slot', 4)->firstOrFail();
        $this->give($c, $pet->name);
        $this->postJson('/api/v1/workshop/reforge', ['item_id' => $pet->id])->assertUnprocessable()->assertJsonPath('message', 'Only weapons, shields and armour can be reforged.');
        $this->assertSame(100, $c->fresh()->gold);
        $this->assertSame(0, InventoryItem::where('suffix', '<>', '')->count());
    }

    public function test_a_reforged_copy_never_merges_into_a_plain_stack_and_survives_equipping(): void
    {
        $c = $this->player(['silver' => 10_000, 'dust' => 100, 'gold' => 100, 'atk' => 50]);
        $iron = $this->give($c, 'Iron Sword', 3);
        $this->roll(1000);
        $r = $this->actingAsPlayer($c)->postJson('/api/v1/workshop/reforge', ['item_id' => $iron->id])->assertOk();
        $this->assertSame('void', $r->json('reforge.to'));
        $rows = InventoryItem::where('character_id', $c->id)->where('item_id', $iron->id)->orderBy('suffix')->get(['suffix', 'quantity'])->toArray();
        $this->assertSame([['suffix' => '', 'quantity' => 2], ['suffix' => 'void', 'quantity' => 1]], $rows);

        // Rerolling the reforged copy moves it, not one of the plain ones.
        $this->roll(1);
        $this->postJson('/api/v1/workshop/reforge', ['item_id' => $iron->id, 'suffix' => 'void'])->assertOk()->assertJsonPath('reforge.from', 'void');
        $this->assertSame(['' => 2, 'bear' => 1], InventoryItem::where('character_id', $c->id)->where('item_id', $iron->id)->pluck('quantity', 'suffix')->all());

        // The bags list it apart, with its suffix.
        $bag = collect($this->getJson('/api/v1/inventory')->json('items'))->where('item.id', $iron->id)->values();
        $this->assertCount(2, $bag);
        $this->assertContains('of the Bear', $bag->pluck('item.suffix.name')->all());

        // Wear the reforged copy, then swap in a plain one: each goes back to its own stack.
        $this->postJson("/api/v1/inventory/{$iron->id}/use", ['suffix' => 'bear'])->assertOk()->assertJsonPath('character.gear.weapon.suffix.key', 'bear');
        $this->assertSame(['' => 2], InventoryItem::where('character_id', $c->id)->where('item_id', $iron->id)->pluck('quantity', 'suffix')->all());
        $this->postJson("/api/v1/inventory/{$iron->id}/use", ['suffix' => null])->assertOk()->assertJsonPath('character.gear.weapon.suffix', null);
        $this->assertSame(['' => 1, 'bear' => 1], InventoryItem::where('character_id', $c->id)->where('item_id', $iron->id)->pluck('quantity', 'suffix')->all());
        $this->postJson("/api/v1/inventory/{$iron->id}/use", ['suffix' => 'bear'])->assertOk();
        $this->postJson('/api/v1/gear/unequip', ['slot' => 'weapon'])->assertOk();
        $this->assertSame(['' => 2, 'bear' => 1], InventoryItem::where('character_id', $c->id)->where('item_id', $iron->id)->pluck('quantity', 'suffix')->all());

        // The merchant takes a plain copy unless told otherwise; salvage names the copy too.
        $this->postJson('/api/v1/merchant/sell', ['item_id' => $iron->id])->assertOk();
        $this->assertSame(['' => 1, 'bear' => 1], InventoryItem::where('character_id', $c->id)->where('item_id', $iron->id)->pluck('quantity', 'suffix')->all());
        $this->postJson("/api/v1/inventory/{$iron->id}/salvage", ['suffix' => 'bear'])->assertOk();
        $this->assertSame(['' => 1], InventoryItem::where('character_id', $c->id)->where('item_id', $iron->id)->pluck('quantity', 'suffix')->all());
    }

    public function test_upgrading_a_reforged_copy_keeps_its_suffix(): void
    {
        $c = $this->player(['silver' => 10_000, 'dust' => 100, 'gold' => 10]);
        $this->roll(1000);
        $this->actingAsPlayer($c)->postJson('/api/v1/workshop/reforge', ['slot' => 'weapon'])->assertOk();
        $this->roll(50);
        $this->postJson('/api/v1/workshop/upgrade', ['slot' => 'weapon'])->assertOk()->assertJsonPath('upgrade.item.suffix.key', 'void');
        $this->assertSame([1, 'void'], [$this->weapon($c)->plus, $this->weapon($c)->suffix]);

        $iron = $this->give($c, 'Iron Sword');
        $this->roll(1000);
        $this->postJson('/api/v1/workshop/reforge', ['item_id' => $iron->id])->assertOk();
        $this->roll(50);
        $this->postJson('/api/v1/workshop/upgrade', ['item_id' => $iron->id, 'suffix' => 'void'])->assertOk();
        $this->assertSame(1, InventoryItem::where('character_id', $c->id)->where('item_id', $iron->id)->where('plus', 1)->where('suffix', 'void')->value('quantity'));
    }

    public function test_a_reforged_copy_keeps_its_suffix_through_the_auction_house(): void
    {
        $seller = $this->player(['silver' => 10_000, 'dust' => 100, 'gold' => 100]);
        $buyer = $this->player(['silver' => 10_000]);
        $iron = $this->give($seller, 'Iron Sword', 2);
        $this->roll(1000);
        $this->actingAsPlayer($seller)->postJson('/api/v1/workshop/reforge', ['item_id' => $iron->id])->assertOk();

        $listing = ['item_id' => $iron->id, 'quantity' => 1, 'starting_bid' => 100, 'buyout' => 500, 'hours' => 24];
        // Reforged copies list as themselves; the plain copy is still there.
        $id = $this->postJson('/api/v1/auctions', $listing + ['suffix' => 'void'])->assertCreated()
            ->assertJsonPath('auction.item.suffix.key', 'void')->assertJsonPath('auction.item.display_name', 'Iron Sword of the Void')->json('auction.id');
        $this->assertSame(['' => 1], InventoryItem::where('character_id', $seller->id)->where('item_id', $iron->id)->pluck('quantity', 'suffix')->all());
        $this->getJson('/api/v1/auctions/items?q=Iron+Sword')->assertJsonPath('data.0.reforged', 1);

        $this->actingAsPlayer($buyer)->postJson("/api/v1/auctions/$id/buyout")->assertOk();
        $this->postJson('/api/v1/notifications/collect')->assertOk();
        $this->assertSame(['void' => 1], InventoryItem::where('character_id', $buyer->id)->where('item_id', $iron->id)->pluck('quantity', 'suffix')->all());

        // A cancelled listing comes home with its suffix too.
        $this->actingAsPlayer($seller)->postJson('/api/v1/workshop/reforge', ['item_id' => $iron->id])->assertOk();
        $id = $this->postJson('/api/v1/auctions', $listing + ['suffix' => 'void'])->assertCreated()->json('auction.id');
        $this->deleteJson("/api/v1/auctions/$id")->assertOk();
        $this->assertSame(['void' => 1], InventoryItem::where('character_id', $seller->id)->where('item_id', $iron->id)->pluck('quantity', 'suffix')->all());
    }

    public function test_a_reforged_copy_keeps_its_suffix_through_a_trade(): void
    {
        $alice = $this->player(['silver' => 10_000, 'dust' => 100, 'gold' => 100], 'Alice');
        $bob = $this->player([], 'Bob');
        $iron = $this->give($alice, 'Iron Sword');
        $this->roll(1000);
        $this->actingAsPlayer($alice)->postJson('/api/v1/workshop/reforge', ['item_id' => $iron->id])->assertOk();

        // Asking to give a plain copy you don't have is refused with a hint.
        $this->postJson('/api/v1/trades', ['to' => 'Bob', 'give' => [['item_id' => $iron->id, 'quantity' => 1]]])->assertUnprocessable()
            ->assertJsonPath('message', 'You only have reforged copies of that. Choose which one.');
        $id = $this->postJson('/api/v1/trades', ['to' => 'Bob', 'give' => [['item_id' => $iron->id, 'suffix' => 'void', 'quantity' => 1]]])->assertCreated()
            ->assertJsonPath('offer.give.items.0.item.suffix.key', 'void')->json('offer.id');
        $this->assertSame(0, InventoryItem::where('character_id', $alice->id)->where('item_id', $iron->id)->count());

        $this->actingAsPlayer($bob)->postJson("/api/v1/trades/$id/accept")->assertOk();
        $this->assertSame(['void' => 1], InventoryItem::where('character_id', $bob->id)->where('item_id', $iron->id)->pluck('quantity', 'suffix')->all());
    }
}
