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
        config(['game.bots.market.makers' => 2, 'game.bots.market.takers' => [3, 3], 'game.bots.market.float_gold' => 0]);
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
        config(['game.bots.market.volatility_pct' => 30, 'game.bots.gold_price' => 100, 'game.bots.market.float_gold' => 0]);
        $market = app(MarketService::class);
        for ($i = 0; $i < 50; $i++) {
            $p = $market->drift();
            $this->assertGreaterThanOrEqual(50, $p);
            $this->assertLessThanOrEqual(150, $p);
        }
    }
    /** Six trading bots holding $gold each. */
    private function bots(int $gold)
    {
        return collect(range(1, 6))->map(function ($i) use ($gold) {
            $c = $this->player(['gold' => $gold, 'silver' => 500_000, 'level' => 10], "Bot$i");
            $c->user->forceFill(['is_bot' => true])->save();

            return $c;
        });
    }

    public function test_the_bots_refill_their_float_bit_by_bit(): void
    {
        Event::fake([ExchangeUpdated::class]);
        $this->bots(100); // 600 of a 6,000 float
        config(['game.bots.market.float_gold' => 6000, 'game.bots.market.refill_pct' => 1, 'game.bots.market.strike_per_mille' => 0]);
        $r = app(MarketService::class)->tick();

        $this->assertSame(54, $r['minted'], '1% of the 5,400 shortfall');
        $this->assertFalse($r['strike']);
        $this->assertSame(654, MarketService::botGold());
        $this->assertSame(['bot_gold' => 654, 'float' => 6000, 'pct' => 11], MarketService::supply());

        // A full float gets nothing.
        config(['game.bots.market.float_gold' => 600]);
        $this->assertSame(0, app(MarketService::class)->tick()['minted']);
    }

    public function test_gold_gets_dear_as_players_buy_up_the_float(): void
    {
        config(['game.bots.gold_price' => 100, 'game.bots.market.volatility_pct' => 0, 'game.bots.market.jump_per_mille' => 0, 'game.bots.market.reversion' => 1, 'game.bots.market.band_pct' => 100]);
        $bots = $this->bots(1000);
        config(['game.bots.market.float_gold' => 6000]);
        $market = app(MarketService::class);
        $this->assertSame(100, $market->drift(), 'full float: the normal price');

        $bots->each(fn ($b) => $b->forceFill(['gold' => 500])->save()); // half bought up
        $this->assertSame(round(100 * 2 ** 0.7), (float) $market->drift(), 'scarce: dearer');

        $bots->each(fn ($b) => $b->forceFill(['gold' => 50])->save());
        $this->assertSame(200, $market->drift(), 'never past the band');
    }

    public function test_a_gold_strike_floods_the_market_and_the_price_falls(): void
    {
        Event::fake([ExchangeUpdated::class]);
        config(['game.bots.gold_price' => 100, 'game.bots.market.volatility_pct' => 0, 'game.bots.market.jump_per_mille' => 0, 'game.bots.market.reversion' => 1]);
        $this->bots(100); // 10% of the float
        config(['game.bots.market.float_gold' => 6000]);
        $market = app(MarketService::class);
        $this->assertSame(150, $market->drift(), 'scarce: at the ceiling');

        config(['game.bots.market.reversion' => 0.03, 'game.bots.market.strike_per_mille' => 1000, 'game.bots.market.strike_pct' => [80, 80], 'game.bots.market.refill_pct' => 0]);
        $r = $market->tick();

        $this->assertTrue($r['strike']);
        $this->assertSame(4800, $r['minted'], '80% of the float');
        $this->assertLessThan(130, $r['fair'], 'the price drops at once, not just a few % a minute');
        $this->assertDatabaseHas('chat_messages', ['body' => '⛏ A rich new gold seam has been struck! Merchants are bringing 4,800 gold to the exchange.']);

        // No strikes while the float is healthy.
        $this->assertFalse($market->tick()['strike']);
    }

    public function test_the_exchange_shows_how_much_gold_the_merchants_hold(): void
    {
        $this->bots(500);
        config(['game.bots.market.float_gold' => 6000]);
        $me = $this->player([], 'Me');
        $this->actingAsPlayer($me)->getJson('/api/v1/exchange')->assertOk()->assertJsonPath('supply', ['bot_gold' => 3000, 'float' => 6000, 'pct' => 50]);
    }

    public function test_the_market_cap_is_all_the_gold_at_the_last_price(): void
    {
        $seller = $this->player(['gold' => 100, 'silver' => 0], 'Seller');
        $buyer = $this->player(['gold' => 0, 'silver' => 100_000], 'Buyer');
        $this->assertNull($this->actingAsPlayer($buyer)->getJson('/api/v1/exchange')->json('market_cap'), 'no trades, no price');
        $this->order($seller, 'sell', 120, 30);
        $this->order($buyer, 'buy', 120, 10);   // 20 gold still on sale

        $res = $this->actingAsPlayer($buyer)->getJson('/api/v1/exchange')->assertOk();
        $this->assertSame(100, $res->json('gold_supply'));
        $this->assertSame(12_000, $res->json('market_cap'));
    }
}
