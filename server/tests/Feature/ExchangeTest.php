<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExchangeTest extends TestCase
{
    private function order(string $side, int $price, int $qty)
    {
        return $this->postJson('/api/v1/exchange/orders', compact('side', 'price', 'qty') + ['quantity' => $qty]);
    }

    public function test_orders_escrow_match_at_the_resting_price_and_take_a_fee(): void
    {
        $seller = $this->player(['gold' => 100, 'silver' => 0], 'Seller');
        $buyer = $this->player(['gold' => 0, 'silver' => 100000], 'Buyer');

        // Two asks: 10 gold @ 500, 10 gold @ 520.
        $this->actingAsPlayer($seller)->order('sell', 500, 10)->assertCreated()->assertJsonPath('filled_now', 0);
        $this->order('sell', 520, 10)->assertCreated();
        $this->assertSame(80, (int) $seller->fresh()->gold, 'gold in escrow');

        // Buyer bids 15 @ 530: fills 10 @ 500 then 5 @ 520, refunds the difference.
        $res = $this->actingAsPlayer($buyer)->order('buy', 530, 15)->assertCreated()->assertJsonPath('filled_now', 15)->assertJsonPath('order.status', 'filled');
        $this->assertSame([['gold' => 10, 'price' => 500], ['gold' => 5, 'price' => 520]], $res->json('fills'));
        $this->assertSame(15, (int) $buyer->fresh()->gold);
        $this->assertSame(100000 - (10 * 500 + 5 * 520), (int) $buyer->fresh()->silver);
        // Seller got the silver minus 2%.
        $this->assertSame((5000 - 100) + (2600 - 52), (int) $seller->fresh()->silver);

        $book = $this->getJson('/api/v1/exchange')->assertOk();
        $this->assertSame([['price' => 520, 'gold' => 5, 'orders' => 1]], $book->json('asks'));
        $this->assertSame(520, $book->json('last_price'));
        $this->assertSame(15, $book->json('volume_24h'));
    }

    public function test_cancel_refunds_and_no_self_matching(): void
    {
        $p = $this->player(['gold' => 10, 'silver' => 10000], 'Trader');
        $this->actingAsPlayer($p);
        $sell = $this->order('sell', 400, 5)->json('order.id');
        $buy = $this->order('buy', 450, 4)->assertJsonPath('filled_now', 0)->json('order.id'); // would cross, but it's you
        $this->deleteJson("/api/v1/exchange/orders/$sell")->assertOk()->assertJsonPath('order.status', 'cancelled');
        $this->deleteJson("/api/v1/exchange/orders/$buy")->assertOk();
        $this->assertSame([10, 10000], [(int) $p->fresh()->gold, (int) $p->fresh()->silver]);
        $this->deleteJson("/api/v1/exchange/orders/$buy")->assertUnprocessable()->assertJsonPath('message', 'That order is already closed.');
    }

    public function test_order_rules(): void
    {
        $p = $this->player(['gold' => 1, 'silver' => 100], 'Poor');
        $this->actingAsPlayer($p);
        $this->order('sell', 100, 5)->assertUnprocessable()->assertJsonPath('message', 'You do not have 5 gold.');
        $this->order('buy', 150, 5)->assertUnprocessable()->assertJsonPath('message', 'You need 750 silver for that order.');
        $this->order('buy', 1, 5)->assertUnprocessable()->assertJsonPath('message', 'Buy orders must be at least 112 silver per gold.');
        $this->order('swap', 1, 1)->assertJsonValidationErrors('side');
        $other = $this->player(['gold' => 5], 'Other');
        $mine = $this->order('sell', 50, 1)->json('order.id');
        $this->actingAsPlayer($other)->deleteJson("/api/v1/exchange/orders/$mine")->assertUnprocessable()->assertJsonPath('message', 'That is not your order.');
    }

    public function test_buy_orders_below_the_fair_price_floor_are_rejected(): void
    {
        config(['game.bots.gold_price' => 200, 'game.exchange.min_buy_pct' => 0.75, 'game.bots.market.silver_ratio_weight' => 0]);
        $buyer = $this->player(['gold' => 0, 'silver' => 100_000], 'LowBidder');
        $this->actingAsPlayer($buyer);

        $this->getJson('/api/v1/exchange')->assertOk()->assertJsonPath('min_buy_price', 150);
        $this->order('buy', 1, 100)->assertUnprocessable()->assertJsonPath('message', 'Buy orders must be at least 150 silver per gold.');
        $this->order('buy', 149, 10)->assertUnprocessable();
        $this->order('buy', 150, 10)->assertCreated();
    }

    public function test_pvp_pillages_silver_locked_in_open_gold_buy_orders(): void
    {
        config(['game.bots.gold_price' => 100, 'game.exchange.min_buy_pct' => 0.75, 'game.bots.market.silver_ratio_weight' => 0, 'game.pvp.pillage_pct' => 0.10]);
        // Strong attacker (level 10) vs weak defender (level 11 so defender cannot counter and fight resolves immediately).
        $attacker = $this->player(['level' => 10, 'atk' => 200, 'def' => 200, 'hp' => 5000, 'max_hp' => 5000, 'silver' => 0], 'Raider');
        $defender = $this->player(['level' => 11, 'atk' => 1, 'def' => 1, 'hp' => 10, 'max_hp' => 10, 'silver' => 20_000], 'Hoarder');

        // Defender parks 19,900 silver across two buy orders (leaving only 100 silver in wallet).
        $this->actingAsPlayer($defender);
        $low = $this->order('buy', 80, 100)->assertCreated()->json('order.id');   // 8,000 silver (lowest price)
        $high = $this->order('buy', 100, 119)->assertCreated()->json('order.id'); // 11,900 silver (higher price)
        $this->assertSame(100, (int) $defender->fresh()->silver);

        $pvp = app(\App\Services\Game\PvpService::class);
        // Stakes count wallet (100) + escrow (19,900) = 20,000 -> 10% = 2,000 silver.
        $preview = $pvp->preview($attacker, $defender->fresh());
        $this->assertSame(2000, $preview['stakes']['win']['silver']);

        $result = $pvp->attack($attacker->fresh(), $defender->fresh());
        $this->assertSame('win', $result['outcome']);
        $this->assertSame(2000, $result['silver']);
        $this->assertSame(2000, (int) $attacker->fresh()->silver);
        // Lowest-priced buy order (8,000) was cancelled to pay the 2,000 pillage; leftover 6,000 stays in defender's wallet + original 100 = 6,100.
        $this->assertSame('cancelled', \App\Models\ExchangeOrder::find($low)->status);
        $this->assertSame('open', \App\Models\ExchangeOrder::find($high)->status);
        $this->assertSame(6100, (int) $defender->fresh()->silver);
    }
}
