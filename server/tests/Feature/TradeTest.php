<?php

namespace Tests\Feature;

use App\Events\ChatMessagePosted;
use App\Models\ChatMessage;
use App\Models\Item;
use App\Models\TradeOffer;
use App\Services\Game\TradeService;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class TradeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([ChatMessagePosted::class]);
    }

    private function offer(array $body)
    {
        return $this->postJson('/api/v1/trades', $body);
    }

    public function test_offer_escrows_and_accept_swaps_everything(): void
    {
        $alice = $this->player(['silver' => 500], 'Alice');
        $bob = $this->player(['silver' => 300], 'Bob');
        $sword = $this->give($alice, 'Iron Sword');
        $totem = $this->give($bob, 'Lucky Totem');

        $res = $this->actingAsPlayer($alice)->offer(['to' => 'Bob', 'give' => [['item_id' => $sword->id, 'quantity' => 1]], 'give_silver' => 100, 'want' => [['item_id' => $totem->id, 'quantity' => 1]], 'want_silver' => 50, 'note' => 'deal?'])
            ->assertCreated()->assertJsonPath('offer.status', 'pending')->assertJsonPath('offer.to', 'Bob');
        // Alice's side is in escrow.
        $this->assertSame(400, (int) $alice->fresh()->silver);
        $this->assertSame(0, $alice->fresh()->quantityOf($sword->id));
        $this->assertTrue(ChatMessage::where('recipient_id', $bob->user_id)->whereNull('sender_id')->exists(), 'Bob is notified');

        $id = $res->json('offer.id');
        $this->actingAsPlayer($bob)->getJson('/api/v1/trades')->assertJsonPath('incoming.0.id', $id)->assertJsonPath('incoming.0.give.silver', 100);
        $this->postJson("/api/v1/trades/$id/accept")->assertOk()->assertJsonPath('offer.status', 'accepted');

        $this->assertSame(1, $bob->fresh()->quantityOf($sword->id));
        $this->assertSame(0, $bob->fresh()->quantityOf($totem->id));
        $this->assertSame(1, $alice->fresh()->quantityOf($totem->id));
        $this->assertSame(300 - 50 + 100, (int) $bob->fresh()->silver);
        $this->assertSame(400 + 50, (int) $alice->fresh()->silver);
        $this->postJson("/api/v1/trades/$id/accept")->assertUnprocessable()->assertJsonPath('message', 'That offer is no longer open.');
    }

    public function test_decline_cancel_and_expiry_refund_the_sender(): void
    {
        $alice = $this->player(['silver' => 500], 'Alice');
        $bob = $this->player([], 'Bob');
        $make = fn () => $this->actingAsPlayer($alice)->offer(['to' => 'Bob', 'give_silver' => 100])->json('offer.id');

        $id = $make();
        $this->actingAsPlayer($bob)->postJson("/api/v1/trades/$id/decline")->assertOk();
        $this->assertSame(500, (int) $alice->fresh()->silver);

        $id = $make();
        $this->actingAsPlayer($bob)->postJson("/api/v1/trades/$id/cancel")->assertUnprocessable()->assertJsonPath('message', 'That is not your offer.');
        $this->actingAsPlayer($alice)->postJson("/api/v1/trades/$id/cancel")->assertOk();
        $this->assertSame(500, (int) $alice->fresh()->silver);

        $id = $make();
        TradeOffer::whereKey($id)->update(['expires_at' => now()->subMinute()]);
        $this->assertSame(1, app(TradeService::class)->expire());
        $this->assertSame(500, (int) $alice->fresh()->silver);
        $this->assertSame('expired', TradeOffer::find($id)->status);
    }

    public function test_accept_fails_cleanly_if_the_recipient_no_longer_has_the_items(): void
    {
        $alice = $this->player(['silver' => 500], 'Alice');
        $bob = $this->player([], 'Bob');
        $totem = $this->give($bob, 'Lucky Totem');
        $id = $this->actingAsPlayer($alice)->offer(['to' => 'Bob', 'give_silver' => 200, 'want' => [['item_id' => $totem->id, 'quantity' => 1]]])->json('offer.id');
        $bob->inventory()->where('item_id', $totem->id)->delete();
        $this->actingAsPlayer($bob)->postJson("/api/v1/trades/$id/accept")->assertUnprocessable();
        $this->assertSame(300, (int) $alice->fresh()->silver, 'nothing moved');
        $this->assertSame('pending', TradeOffer::find($id)->status);
    }

    public function test_trade_rules(): void
    {
        $alice = $this->player(['silver' => 50], 'Alice');
        $this->player([], 'Bob');
        $bot = \App\Models\User::factory()->create(['name' => 'Botty', 'is_bot' => true]);
        app(\App\Services\Game\CharacterService::class)->createFor($bot);
        $this->actingAsPlayer($alice);
        $this->offer(['to' => 'Alice', 'give_silver' => 1])->assertUnprocessable()->assertJsonPath('message', 'You cannot trade with yourself.');
        $this->offer(['to' => 'Botty', 'give_silver' => 1])->assertUnprocessable()->assertJsonPath('message', "Botty is a bot and doesn't trade.");
        $this->offer(['to' => 'Bob'])->assertUnprocessable()->assertJsonPath('message', 'Add something to give or ask for.');
        $this->offer(['to' => 'Bob', 'give_silver' => 999])->assertUnprocessable()->assertJsonPath('message', 'You do not have that much silver.');
        $this->offer(['to' => 'Bob', 'give' => [['item_id' => Item::idByKey('crate_hunter'), 'quantity' => 1]]])
            ->assertUnprocessable()->assertJsonPath('message', 'Starter pack items are bound to you and cannot be sold or traded.');
        $this->offer(['to' => 'Bob', 'give' => [['item_id' => Item::idByKey('key_cache'), 'quantity' => 1]]])
            ->assertUnprocessable()->assertJsonPath('message', 'Cache Keys cannot be traded.');
        $this->getJson('/api/v1/players/Bob/tradeable')->assertOk()->assertJsonPath('player', 'Bob');
    }

    public function test_partner_search_finds_every_matching_player_but_you_and_bots(): void
    {
        $me = $this->player([], 'Alice');
        foreach (range(1, 60) as $i) {
            $this->player([], "Filler{$i}");
        }
        $this->player([], 'Zed');
        $this->player([], 'Zedekiah');
        $this->player([], 'AzZy');
        $bot = \App\Models\User::factory()->create(['name' => 'Zedbot', 'is_bot' => true]);
        app(\App\Services\Game\CharacterService::class)->createFor($bot);

        $names = fn (string $q) => collect($this->actingAsPlayer($me)->getJson('/api/v1/trades/partners?q='.urlencode($q))->assertOk()->json('players'))->pluck('name')->all();
        $this->assertSame(['Zed', 'Zedekiah', 'AzZy'], $names('z'));
        $this->assertSame(['Zed', 'Zedekiah'], $names('zed'));
        $this->assertSame([], $names('Alice'));
        $this->assertSame([], $names('%'));
        $this->assertCount(8, $names(''));
        $this->assertNotContains('Alice', $names(''));
    }
}
