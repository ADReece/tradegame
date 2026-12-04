<?php

namespace Tests\Feature;

use App\Events\ChatMessagePosted;
use App\Models\ChatMessage;
use App\Models\GoldOrder;
use App\Models\Item;
use App\Services\Game\ShopService;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class ShopAndCratesTest extends TestCase
{
    public function test_energy_potions_are_gold_only(): void
    {
        $c = $this->player(['gold' => 100, 'silver' => 10000]);
        $this->actingAsPlayer($c)->postJson('/api/v1/shop/gold', ['key' => 'potion_energy', 'quantity' => 5])->assertOk()->assertJsonPath('character.gold', 55);
        $this->postJson('/api/v1/shop/silver', ['key' => 'potion_energy', 'quantity' => 1])->assertUnprocessable()->assertJsonPath('message', 'The merchant does not sell that.');
        $this->postJson('/api/v1/shop/silver', ['key' => 'potion_hp', 'quantity' => 2])->assertOk()->assertJsonPath('character.silver', 10000 - 240);
        $this->postJson('/api/v1/shop/gold', ['key' => 'key_cache', 'quantity' => 7])->assertUnprocessable();
        $this->postJson('/api/v1/shop/gold', ['key' => 'key_cache', 'quantity' => 12])->assertUnprocessable()->assertJsonPath('message', 'You need 1,400 gold for that.');
        $shop = $this->getJson('/api/v1/shop')->assertOk();
        $this->assertNotContains('potion_energy', collect($shop->json('merchant'))->pluck('item.key')->all());
        $this->assertFalse($shop->json('payments_enabled'));
        $this->assertNotContains('crate_gilded', collect($shop->json('gold'))->pluck('item.key')->all(), 'crates are never sold');
        $this->postJson('/api/v1/shop/gold', ['key' => 'crate_gilded', 'quantity' => 1])->assertJsonValidationErrors('key');
    }

    public function test_opening_a_crate_needs_a_key_and_awards_from_its_pool(): void
    {
        $c = $this->player();
        $c->inventory()->whereIn('item_id', [Item::idByKey('key_cache'), Item::idByKey('crate_hunter')])->delete(); // start without the starter pack's crates and keys
        $crate = $this->give($c, 'crate_hunter', 2);
        $this->actingAsPlayer($c)->postJson("/api/v1/crates/{$crate->id}/open")->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'Cache Key'));
        $this->give($c, 'key_cache');
        $res = $this->postJson("/api/v1/crates/{$crate->id}/open")->assertOk()->assertJsonCount(60, 'reel')->assertJsonPath('index', 52);
        $won = Item::find($res->json('item.id'));
        $this->assertSame('crate', $won->source);
        $this->assertLessThanOrEqual(1, $won->crate_tier);
        $this->assertSame($res->json('item.id'), $res->json('reel.52.id'));
        $this->assertSame(1, $c->fresh()->quantityOf($won->id) >= 1 ? 1 : 0);
        $this->assertSame(1, $c->fresh()->quantityOf($crate->id));
        $this->assertSame(0, $c->fresh()->quantityOf(Item::idByKey('key_cache')));
        $this->assertDatabaseCount('crate_openings', 1);
    }

    public function test_pity_forces_legendary_and_resets(): void
    {
        $c = $this->player(['crate_pity' => config('game.pity_threshold') - 1, 'level' => 65]);
        $crate = $this->give($c, 'crate_hunter');
        $this->give($c, 'key_cache');
        $res = $this->actingAsPlayer($c)->postJson("/api/v1/crates/{$crate->id}/open")->assertOk();
        $this->assertGreaterThanOrEqual(5, $res->json('item.rarity'));
        $this->assertSame(0, $res->json('pity'));
    }

    public function test_low_level_players_never_pull_epics_and_build_no_pity(): void
    {
        $c = $this->player(['crate_pity' => config('game.pity_threshold') - 1, 'level' => 29]);
        for ($i = 0; $i < 5; $i++) {
            $crate = $this->give($c, 'crate_void');
            $this->give($c, 'key_cache');
            $res = $this->actingAsPlayer($c)->postJson("/api/v1/crates/{$crate->id}/open")->assertOk();
            $this->assertLessThanOrEqual(3, $res->json('item.rarity'));
            $this->assertLessThanOrEqual(3, max(array_column($res->json('reel'), 'rarity')), 'no unwinnable Epics spinning past');
            $this->assertSame(config('game.pity_threshold') - 1, $res->json('pity'));
        }
        $this->getJson('/api/v1/character')->assertOk()->assertJsonPath('character.pity_active', false);
    }

    public function test_crate_preview_folds_odds_above_the_players_rarity_cap(): void
    {
        $this->actingAsPlayer($this->player(['level' => 40]));
        $r = $this->getJson('/api/v1/crates')->assertOk()->assertJsonPath('pity_active', false);
        $odds = $r->json('tiers.0.odds');
        $this->assertSame(['2', '3', '4'], array_map('strval', array_keys($odds)));
        $this->assertEqualsWithDelta(100, array_sum($odds), 0.001);
        $this->assertLessThanOrEqual(4, collect($r->json('tiers.0.contents'))->max('rarity'));

        $this->actingAsPlayer($this->player(['level' => 65], 'Veteran'));
        $this->getJson('/api/v1/crates')->assertOk()->assertJsonPath('pity_active', true)->assertJsonPath('tiers.0.odds.6', 0.4);
    }

    public function test_non_crates_cannot_be_opened_and_forge_costs_dust(): void
    {
        $c = $this->player(['dust' => 1500]);
        $sword = Item::byKey('bronze_sword');
        $this->actingAsPlayer($c)->postJson("/api/v1/crates/{$sword->id}/open")->assertUnprocessable();
        $legend = Item::where('source', 'crate')->where('rarity', 5)->first();
        $this->postJson("/api/v1/forge/{$legend->id}")->assertOk()->assertJsonPath('character.dust', 300);
        $this->postJson("/api/v1/forge/{$legend->id}")->assertUnprocessable();
        $this->getJson('/api/v1/crates')->assertOk()->assertJsonCount(4, 'tiers');
    }

    public function test_stripe_webhook_credits_gold_exactly_once(): void
    {
        config(['game.stripe.webhook_secret' => 'whsec_test', 'game.stripe.secret_key' => 'sk_test']);
        $c = $this->player();
        $order = GoldOrder::create(['user_id' => $c->user_id, 'package' => 'pouch', 'gold' => 500, 'amount' => 499, 'currency' => 'gbp']);
        $payload = json_encode(['type' => 'checkout.session.completed', 'data' => ['object' => ['id' => 'cs_1', 'payment_status' => 'paid', 'metadata' => ['order_id' => (string) $order->id]]]]);
        $sig = fn ($p) => 't='.time().',v1='.hash_hmac('sha256', time().'.'.$p, 'whsec_test');

        $this->call('POST', '/api/v1/webhooks/stripe', [], [], [], ['HTTP_STRIPE_SIGNATURE' => 't=1,v1=bad', 'CONTENT_TYPE' => 'application/json'], $payload)->assertStatus(400);
        $this->call('POST', '/api/v1/webhooks/stripe', [], [], [], ['HTTP_STRIPE_SIGNATURE' => $sig($payload), 'CONTENT_TYPE' => 'application/json'], $payload)->assertOk();
        $this->call('POST', '/api/v1/webhooks/stripe', [], [], [], ['HTTP_STRIPE_SIGNATURE' => $sig($payload), 'CONTENT_TYPE' => 'application/json'], $payload)->assertOk();
        $this->assertSame(500, (int) $c->fresh()->gold);
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertTrue(ShopService::verifyStripeSignature($payload, $sig($payload), 'whsec_test'));
    }

    public function test_opening_several_crates_at_once(): void
    {
        $c = $this->player();  // starter pack: 2 bound Hunter's Caches + 2 bound keys
        $crate = $this->give($c, 'crate_hunter', 4);
        $this->give($c, 'key_cache', 3);
        $this->actingAsPlayer($c)->postJson("/api/v1/crates/{$crate->id}/open", ['quantity' => 6])
            ->assertUnprocessable()->assertJsonPath('message', 'You can open at most 5 (you have 6 crates and 5 keys).');
        $res = $this->postJson("/api/v1/crates/{$crate->id}/open", ['quantity' => 5])->assertOk()
            ->assertJsonCount(5, 'items')->assertJsonPath('crates_left', 1)->assertJsonPath('keys_left', 0);
        $best = max(array_column($res->json('items'), 'rarity'));
        $this->assertSame($best, $res->json('item.rarity'), 'the headline prize is the best one');
        $this->assertSame($res->json('item.id'), $res->json('reel.52.id'));
        $this->assertDatabaseCount('crate_openings', 5);
        $this->postJson("/api/v1/crates/{$crate->id}/open", ['quantity' => 51])->assertJsonValidationErrors('quantity');
    }

    public function test_selling_to_the_merchant(): void
    {
        $c = $this->player(['silver' => 0]);
        $axe = $this->give($c, 'Iron Axe', 2); // common, level 5: (16 + 8*5) * 1 = 56 each
        $res = $this->actingAsPlayer($c)->getJson('/api/v1/inventory')->json('items');
        $this->assertSame(56, collect($res)->firstWhere('item.name', 'Iron Axe')['item']['sell_value']);
        $this->postJson('/api/v1/merchant/sell', ['item_id' => $axe->id, 'quantity' => 2])->assertOk()
            ->assertJsonPath('sold.silver_earned', 112)->assertJsonPath('character.silver', 112);
        $this->assertSame(0, $c->fresh()->quantityOf($axe->id));
        // Potions at about half price; keys and bound starter crates are refused.
        $this->postJson('/api/v1/merchant/sell', ['item_id' => Item::idByKey('potion_hp'), 'quantity' => 1])->assertOk()->assertJsonPath('sold.silver_earned', 60);
        $this->postJson('/api/v1/merchant/sell', ['item_id' => Item::idByKey('key_cache')])->assertUnprocessable()->assertJsonPath('message', 'The merchant does not buy that.');
        $this->postJson('/api/v1/merchant/sell', ['item_id' => Item::idByKey('crate_hunter')])->assertUnprocessable()->assertJsonPath('message', 'Starter pack items are bound to you and cannot be sold or traded.');
        $this->give($c, 'crate_hunter');
        $this->postJson('/api/v1/merchant/sell', ['item_id' => Item::idByKey('crate_hunter')])->assertOk()->assertJsonPath('sold.silver_earned', 100);
    }

    public function test_selling_several_items_to_the_merchant_at_once(): void
    {
        $c = $this->player(['silver' => 0]);
        $axe = $this->give($c, 'Iron Axe', 3); // 56 each
        $potion = $this->give($c, 'potion_hp', 2); // 60 each
        $this->actingAsPlayer($c)->postJson('/api/v1/merchant/sell-many', ['items' => [['item_id' => $axe->id, 'quantity' => 2], ['item_id' => $potion->id, 'quantity' => 2]]])
            ->assertOk()->assertJsonPath('sold.quantity', 4)->assertJsonPath('sold.silver_earned', 232)->assertJsonPath('character.silver', 232);
        $this->assertSame(1, $c->fresh()->quantityOf($axe->id));

        // A key in the batch: nothing is sold.
        $this->postJson('/api/v1/merchant/sell-many', ['items' => [['item_id' => $axe->id], ['item_id' => Item::idByKey('key_cache')]]])
            ->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_ends_with($m, 'The merchant does not buy that.'));
        $this->assertSame(1, $c->fresh()->quantityOf($axe->id));
        $this->assertSame(232, $c->fresh()->silver);
    }

    public function test_legendary_pulls_are_announced_in_chat_with_the_item_linked(): void
    {
        Event::fake([ChatMessagePosted::class]);
        $c = $this->player(['crate_pity' => config('game.pity_threshold') - 1, 'level' => 65], 'Lucky');
        $crate = $this->give($c, 'crate_hunter');
        $this->give($c, 'key_cache');
        $won = $this->actingAsPlayer($c)->postJson("/api/v1/crates/{$crate->id}/open")->assertOk()->json('item');

        $m = $this->getJson('/api/v1/chat')->assertOk()->json('messages');
        $news = collect($m)->firstWhere('item.id', $won['id']);
        $this->assertNotNull($news);
        $this->assertTrue($news['system']);
        $this->assertFalse($news['whisper']);
        $this->assertSame('Lucky', $news['about']);
        $this->assertStringContainsString("Lucky pulled a {$won['rarity_name']} {$won['name']} from a ", $news['text']);
        $this->assertSame($won['rarity_name'], $news['item']['rarity_name']);
        Event::assertDispatched(ChatMessagePosted::class, fn ($e) => $e->broadcastWith()['item']['id'] === $won['id']);
    }

    public function test_ordinary_pulls_are_not_announced(): void
    {
        config(['game.announce_crate_rarity' => 7]); // nothing reaches it
        $c = $this->player([], 'Meh');
        $crate = $this->give($c, 'crate_hunter');
        $this->give($c, 'key_cache');
        $this->actingAsPlayer($c)->postJson("/api/v1/crates/{$crate->id}/open")->assertOk();
        $this->assertSame(0, ChatMessage::whereNotNull('item_id')->count());
    }

    public function test_health_potions_get_much_dearer_after_twenty_a_day(): void
    {
        $c = $this->player(['silver' => 1_000_000]);
        $this->actingAsPlayer($c);
        $buy = fn (string $key, int $qty) => $this->postJson('/api/v1/shop/silver', ['key' => $key, 'quantity' => $qty]);

        $this->getJson('/api/v1/shop')->assertJsonPath('merchant.0.price', 120)->assertJsonPath('merchant_daily.bought_today', 0)
            ->assertJsonPath('merchant_daily.tiers.1', ['from' => 21, 'to' => 50, 'multiplier' => 10]);

        $buy('potion_hp', 18)->assertOk()->assertJsonPath('bought.silver_spent', 18 * 120);
        // 2 more at the normal price, then 3 at 10x; the greater potion shares the count.
        $buy('potion_hp', 5)->assertOk()->assertJsonPath('bought.silver_spent', 2 * 120 + 3 * 1200);
        $buy('potion_hp_greater', 1)->assertOk()->assertJsonPath('bought.silver_spent', 9000);
        $this->getJson('/api/v1/shop')->assertJsonPath('merchant.0.price', 1200)->assertJsonPath('merchant_daily.bought_today', 24);

        // Past 50 it's 50x.
        $buy('potion_hp', 30)->assertOk()->assertJsonPath('bought.silver_spent', 26 * 1200 + 4 * 6000);
        $this->getJson('/api/v1/shop')->assertJsonPath('merchant.0.price', 6000);

        // A new day resets it.
        $this->travelTo(now()->utc()->addDay()->startOfDay()->addMinute());
        $this->getJson('/api/v1/shop')->assertJsonPath('merchant.0.price', 120)->assertJsonPath('merchant_daily.bought_today', 0);
        $buy('potion_hp', 1)->assertOk()->assertJsonPath('bought.silver_spent', 120);
    }

    public function test_you_cannot_afford_the_steep_price_by_accident(): void
    {
        $c = $this->player(['silver' => 3000]);
        $c->forceFill(['merchant_potions_today' => 20, 'merchant_potions_on' => now()->utc()->toDateString()])->save();
        $this->actingAsPlayer($c)->postJson('/api/v1/shop/silver', ['key' => 'potion_hp', 'quantity' => 3])
            ->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, '3,600') && str_contains($m, 'cost more'));
        $this->assertSame(3000, (int) $c->fresh()->silver);
    }
}
