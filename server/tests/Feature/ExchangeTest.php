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
        $this->order('buy', 100, 5)->assertUnprocessable()->assertJsonPath('message', 'You need 500 silver for that order.');
        $this->order('swap', 1, 1)->assertJsonValidationErrors('side');
        $other = $this->player(['gold' => 5], 'Other');
        $mine = $this->order('sell', 50, 1)->json('order.id');
        $this->actingAsPlayer($other)->deleteJson("/api/v1/exchange/orders/$mine")->assertUnprocessable()->assertJsonPath('message', 'That is not your order.');
    }
}
