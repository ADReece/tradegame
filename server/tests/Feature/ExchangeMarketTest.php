<?php

namespace Tests\Feature;

use App\Events\ExchangeUpdated;
use App\Models\Character;
use App\Models\ExchangeFill;
use App\Models\ExchangeOrder;
use App\Services\Game\MarketService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/** The exchange as a live market: candles, ticker, live updates, and bots trading. */
class ExchangeMarketTest extends TestCase
{
    private function order(Character $c, string $side, int $price, int $qty)
    {
        return $this->actingAsPlayer($c)->postJson('/api/v1/exchange/orders', ['side' => $side, 'price' => $price, 'quantity' => $qty])->assertCreated();
    }

    public function test_candles_group_trades_and_carry_the_price_through_quiet_spells(): void
    {
        $seller = $this->player(['gold' => 100, 'silver' => 0], 'Seller');
        $buyer = $this->player(['gold' => 0, 'silver' => 1_000_000], 'Buyer');
        Carbon::setTestNow('2026-12-03 10:01:00');
        $this->order($seller, 'sell', 100, 5);
        $this->order($buyer, 'buy', 100, 2);              // 10:01 trade @100
        $this->order($seller, 'sell', 90, 3);
        $this->order($buyer, 'buy', 100, 6);              // fills 3 @90, then 3 @100
        Carbon::setTestNow('2026-12-03 10:31:00');
        $this->order($seller, 'sell', 120, 1);
        $this->order($buyer, 'buy', 120, 1);              // 10:31 trade @120
        Carbon::setTestNow('2026-12-03 10:50:00');

        $c = $this->actingAsPlayer($buyer)->getJson('/api/v1/exchange/candles?interval=15m')->assertOk()->json('candles');
        $by = collect($c)->keyBy(fn ($k) => date('H:i', $k['t']));
        $this->assertSame(['o' => 100, 'h' => 100, 'l' => 90, 'c' => 100, 'v' => 8], array_diff_key($by['10:00'], ['t' => 0]));
        $this->assertSame(['o' => 100, 'h' => 100, 'l' => 100, 'c' => 100, 'v' => 0], array_diff_key($by['10:15'], ['t' => 0]), 'quiet: carries the close');
        $this->assertSame(120, $by['10:30']['c']);
        $this->assertSame(120, $by['10:45']['o']);
        $this->assertFalse($by->has('09:45'), 'nothing before the first trade');

        $this->getJson('/api/v1/exchange/candles?interval=7m')->assertUnprocessable();
        Carbon::setTestNow();
    }

    public function test_the_ticker_shows_change_trade_sides_and_your_trades(): void
    {
        $seller = $this->player(['gold' => 100, 'silver' => 0], 'Seller');
        $buyer = $this->player(['gold' => 0, 'silver' => 1_000_000], 'Buyer');
        Carbon::setTestNow(now()->subDays(2));
        $this->order($seller, 'sell', 100, 1);
        $this->order($buyer, 'buy', 100, 1);
        Carbon::setTestNow();
        $this->order($buyer, 'buy', 110, 4);
        $this->order($seller, 'sell', 110, 4);           // seller takes the bid: a sell

        $res = $this->actingAsPlayer($seller)->getJson('/api/v1/exchange')->assertOk();
        $this->assertSame(110, $res->json('last_price'));
        $this->assertSame(100, $res->json('open_24h'));
        $this->assertSame(10, $res->json('change_24h'));
        $this->assertEquals(10, $res->json('change_pct_24h'));
        $this->assertSame(4, $res->json('volume_24h'));
        $this->assertSame('sell', $res->json('recent.0.side'));
        $this->assertSame('buy', $res->json('recent.1.side'));
        $this->assertSame(['sell', 'sell'], array_column($res->json('my_trades'), 'side'));
        $this->assertSame(9, $res->json('my_trades.0.fee'), '2% of 440, rounded up');
        $this->assertSame('buy', $this->actingAsPlayer($buyer)->getJson('/api/v1/exchange')->json('my_trades.0.side'));
    }

    public function test_placing_and_cancelling_tell_pages_to_refresh(): void
    {
        Event::fake([ExchangeUpdated::class]);
        $seller = $this->player(['gold' => 100, 'silver' => 0], 'Seller');
        $buyer = $this->player(['gold' => 0, 'silver' => 100_000], 'Buyer');
        $id = $this->order($seller, 'sell', 100, 5)->json('order.id');
        $this->order($buyer, 'buy', 100, 2);
        Event::assertDispatched(ExchangeUpdated::class, fn ($e) => $e->trades === 1 && $e->lastPrice === 100);
        $this->actingAsPlayer($seller)->deleteJson("/api/v1/exchange/orders/$id")->assertOk();
        Event::assertDispatchedTimes(ExchangeUpdated::class, 3);
    }

    public function test_bots_make_a_market_and_trade_without_creating_gold(): void
    {
        Event::fake([ExchangeUpdated::class]);
        $bots = collect(range(1, 6))->map(function ($i) {
            $c = $this->player(['gold' => 200, 'silver' => 50_000, 'level' => 10], "Bot$i");
            $c->user->forceFill(['is_bot' => true])->save();

            return $c;
        });
        $gold = fn () => (int) Character::sum('gold') + (int) ExchangeOrder::where('status', 'open')->where('side', 'sell')->sum('remaining');
        $before = $gold();
        config(['game.bots.market.makers' => 2, 'game.bots.market.takers' => [3, 3]]);
        $market = app(MarketService::class);
        for ($i = 0; $i < 15; $i++) {
            $market->tick();
        }

        $this->assertGreaterThan(0, ExchangeOrder::where('side', 'buy')->count());
        $this->assertGreaterThan(0, ExchangeOrder::where('side', 'sell')->count());
        $this->assertGreaterThan(0, ExchangeFill::count(), 'traders hit the quotes');
        $this->assertSame($before, $gold(), 'gold only changes hands');
        $this->assertTrue($bots->every(fn ($b) => $b->fresh()->silver >= 0 && $b->fresh()->gold >= 0));
        Event::assertDispatchedTimes(ExchangeUpdated::class, 15); // one per minute, not one per order
        // Prices stay near gold_price.
        $this->assertTrue(ExchangeFill::pluck('price')->every(fn ($p) => $p > 75 && $p < 225));
    }

    public function test_the_fair_price_stays_within_its_band(): void
    {
        config(['game.bots.market.volatility_pct' => 30, 'game.bots.gold_price' => 100]);
        $market = app(MarketService::class);
        for ($i = 0; $i < 50; $i++) {
            $p = $market->drift();
            $this->assertGreaterThanOrEqual(50, $p);
            $this->assertLessThanOrEqual(150, $p);
        }
    }
}
