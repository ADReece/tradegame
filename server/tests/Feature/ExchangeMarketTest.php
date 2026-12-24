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
        config(['game.exchange.min_buy_pct' => 0]);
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
        config(['game.exchange.min_buy_pct' => 0]);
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
        config(['game.exchange.min_buy_pct' => 0]);
        Event::fake([ExchangeUpdated::class]);
        $seller = $this->player(['gold' => 100, 'silver' => 0], 'Seller');
        $buyer = $this->player(['gold' => 0, 'silver' => 100_000], 'Buyer');
        $id = $this->order($seller, 'sell', 100, 5)->json('order.id');
        $this->order($buyer, 'buy', 100, 2);
        Event::assertDispatched(ExchangeUpdated::class, fn ($e) => $e->trades === 1 && $e->lastPrice === 100);
        $this->actingAsPlayer($seller)->deleteJson("/api/v1/exchange/orders/$id")->assertOk();
        Event::assertDispatchedTimes(ExchangeUpdated::class, 3);
    }

    /** Four dedicated exchange brokers holding $gold each. */
    private function brokers(int $gold, int $silver = 500_000)
    {
        $brokers = app(MarketService::class)->ensureBrokers(4);
        $brokers->each(fn (Character $b) => $b->forceFill(['gold' => $gold, 'silver' => $silver])->save());

        return $brokers;
    }

    public function test_bots_make_a_market_and_trade_without_creating_gold(): void
    {
        Event::fake([ExchangeUpdated::class]);
        $brokers = $this->brokers(200, 500_000);
        $gold = fn () => (int) Character::sum('gold') + (int) ExchangeOrder::where('status', 'open')->where('side', 'sell')->sum('remaining');
        $before = $gold();
        config(['game.bots.market.makers' => 4, 'game.bots.market.takers' => [3, 3], 'game.bots.market.float_gold' => 0]);
        $market = app(MarketService::class);
        for ($i = 0; $i < 15; $i++) {
            $market->tick();
        }

        $this->assertGreaterThan(0, ExchangeOrder::where('side', 'buy')->count());
        $this->assertGreaterThan(0, ExchangeOrder::where('side', 'sell')->count());
        $this->assertGreaterThan(0, ExchangeFill::count(), 'traders hit the quotes');
        $this->assertSame($before, $gold(), 'gold only changes hands');
        $this->assertTrue($brokers->every(fn ($b) => $b->fresh()->silver >= 0 && $b->fresh()->gold >= 0));
        Event::assertDispatched(ExchangeUpdated::class); // at most one per minute, never one per order
        // Prices stay near gold_price.
        $this->assertTrue(ExchangeFill::pluck('price')->every(fn ($p) => $p > 75 && $p < 225));
    }

    public function test_the_fair_price_stays_within_its_band(): void
    {
        config(['game.bots.market.volatility_pct' => 30, 'game.bots.gold_price' => 100, 'game.bots.market.float_gold' => 0, 'game.bots.market.silver_ratio_weight' => 0]);
        $market = app(MarketService::class);
        for ($i = 0; $i < 50; $i++) {
            $p = $market->drift();
            $this->assertGreaterThanOrEqual(50, $p);
            $this->assertLessThanOrEqual(150, $p);
        }
    }

    public function test_the_bots_refill_their_float_bit_by_bit(): void
    {
        Event::fake([ExchangeUpdated::class]);
        $this->brokers(150); // 600 of a 6,000 float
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
        config(['game.bots.gold_price' => 100, 'game.bots.market.volatility_pct' => 0, 'game.bots.market.jump_per_mille' => 0, 'game.bots.market.reversion' => 1, 'game.bots.market.band_pct' => 100, 'game.bots.market.silver_ratio_weight' => 0]);
        $brokers = $this->brokers(1500); // 6,000 full float
        config(['game.bots.market.float_gold' => 6000]);
        $market = app(MarketService::class);
        $this->assertSame(100, $market->drift(), 'full float: the normal price');

        $brokers->each(fn ($b) => $b->forceFill(['gold' => 750])->save()); // half bought up
        $this->assertSame(round(100 * 2 ** 0.7), (float) $market->drift(), 'scarce: dearer');

        $brokers->each(fn ($b) => $b->forceFill(['gold' => 75])->save());
        $this->assertSame(200, $market->drift(), 'never past the band');
    }

    public function test_a_gold_strike_floods_the_market_and_the_price_falls(): void
    {
        Event::fake([ExchangeUpdated::class]);
        config(['game.bots.gold_price' => 100, 'game.bots.market.volatility_pct' => 0, 'game.bots.market.jump_per_mille' => 0, 'game.bots.market.reversion' => 1, 'game.bots.market.silver_ratio_weight' => 0]);
        $this->brokers(150); // 600 = 10% of the float
        config(['game.bots.market.float_gold' => 6000]);
        $market = app(MarketService::class);
        $this->assertSame(150, $market->drift(), 'scarce: at the ceiling');

        config(['game.bots.market.reversion' => 0.03, 'game.bots.market.strike_per_mille' => 1000, 'game.bots.market.strike_pct' => [80, 80], 'game.bots.market.refill_pct' => 0]);
        $r = $market->tick();

        $this->assertTrue($r['strike']);
        $this->assertSame(4800, $r['minted'], '80% of the float');
        $this->assertLessThan(140, $r['fair'], 'the price drops meaningfully on a strike');
        $this->assertDatabaseHas('chat_messages', ['body' => '⛏ A rich new gold seam has been struck! Merchants are bringing 4,800 gold to the exchange.']);

        // No strikes while the float is healthy.
        $this->assertFalse($market->tick()['strike']);
    }

    public function test_the_exchange_shows_how_much_gold_the_merchants_hold(): void
    {
        $this->brokers(750); // 3,000 of 6,000 float
        config(['game.bots.market.float_gold' => 6000]);
        $me = $this->player([], 'Me');
        $this->actingAsPlayer($me)->getJson('/api/v1/exchange')->assertOk()->assertJsonPath('supply', ['bot_gold' => 3000, 'float' => 6000, 'pct' => 50]);
    }

    public function test_the_market_cap_is_all_the_gold_at_the_last_price(): void
    {
        config(['game.exchange.min_buy_pct' => 0]);
        $seller = $this->player(['gold' => 100, 'silver' => 0], 'Seller');
        $buyer = $this->player(['gold' => 0, 'silver' => 100_000], 'Buyer');
        $this->assertNull($this->actingAsPlayer($buyer)->getJson('/api/v1/exchange')->json('market_cap'), 'no trades, no price');
        $this->order($seller, 'sell', 120, 30);
        $this->order($buyer, 'buy', 120, 10);   // 20 gold still on sale

        $res = $this->actingAsPlayer($buyer)->getJson('/api/v1/exchange')->assertOk();
        $this->assertSame(100, $res->json('gold_supply'));
        $this->assertSame(12_000, $res->json('market_cap'));
    }

    public function test_exchange_brokers_are_unattackable_and_hidden_from_rankings_and_bot_turns(): void
    {
        $brokers = $this->brokers(1000, 10_000_000);
        $human = $this->player(['level' => 1], 'Challenger');
        $wanderer = $this->player(['level' => 1, 'silver' => 1000], 'Wanderer1');
        $wanderer->user->forceFill(['is_bot' => true])->save();

        // Brokers cannot be attacked by players or bots.
        $pvp = app(\App\Services\Game\PvpService::class);
        $this->assertNotNull($pvp->cannotAttack($human, $brokers->first()));
        $this->assertNotNull($pvp->cannotAttack($wanderer, $brokers->first()));

        // Brokers are excluded from Blood Ranks.
        $names = collect($this->actingAsPlayer($human)->getJson('/api/v1/players')->assertOk()->json('players'))->pluck('name');
        $this->assertContains('Challenger', $names);
        $this->assertContains('Wanderer1', $names);
        $this->assertFalse($names->contains(fn ($n) => str_starts_with($n, 'exchange-broker-')));

        // BotService::act() only runs wandering bots, never exchange brokers.
        $this->assertSame(1, app(\App\Services\Game\BotService::class)->act(10));
    }

    public function test_gold_injection_goes_only_to_brokers_never_wandering_bots(): void
    {
        Event::fake([ExchangeUpdated::class]);
        $wanderer = $this->player(['gold' => 5, 'silver' => 500, 'level' => 5], 'WandererGold');
        $wanderer->user->forceFill(['is_bot' => true])->save();

        config(['game.bots.market.float_gold' => 4000, 'game.bots.market.refill_pct' => 5, 'game.bots.market.strike_per_mille' => 0]);
        $r = app(MarketService::class)->tick();

        $this->assertSame(200, $r['minted']);
        $this->assertSame(5, (int) $wanderer->fresh()->gold, 'wandering bot receives zero minted gold');
        $this->assertSame(500, (int) $wanderer->fresh()->silver, 'wandering bot receives zero broker silver');
        $this->assertSame(200, MarketService::botGold());
    }

    public function test_fair_price_appreciates_over_time_and_tracks_silver_economy(): void
    {
        config([
            'game.bots.gold_price' => 150,
            'game.bots.market.growth_pct_per_day' => 2.0,
            'game.bots.market.silver_ratio_weight' => 0.25,
            'game.bots.market.volatility_pct' => 0,
            'game.bots.market.jump_per_mille' => 0,
            'game.bots.market.reversion' => 1,
            'game.bots.market.float_gold' => 0,
        ]);
        $market = app(MarketService::class);
        $day0 = $market->drift();
        $this->assertSame(150, $day0);

        // Simulate 30 days elapsed since last wipe + a wealthy silver economy.
        $admin = $this->player(['silver' => 5_000_000, 'gold' => 500], 'RichPlayer');
        $admin->user->forceFill(['is_admin' => true])->save();
        \App\Models\AdminAction::create(['user_id' => $admin->user_id, 'action' => 'wipe', 'summary' => 'test', 'created_at' => now()->subDays(30)]);

        $day30 = $market->drift();
        $this->assertGreaterThan(225, $day30, 'fair price appreciates past the old 225 ceiling as days and silver grow');
        // With 5M silver / 500 gold = 10,000 silver/gold at 25% weight, fundamental tracks silver_per_gold linearly.
        $this->assertGreaterThan(2000, $market->fundamental());
    }

    public function test_brokers_maintain_passive_multi_tier_ask_ladder_without_dumping_cheap(): void
    {
        Event::fake([ExchangeUpdated::class]);
        $this->brokers(1000, 1_000_000);
        // A player posts a bid above fair price; brokers must NOT dump below their fair-price ladder.
        $buyer = $this->player(['silver' => 500_000, 'gold' => 0], 'BigBuyer');
        $this->order($buyer, 'buy', 180, 100);

        config([
            'game.bots.gold_price' => 150,
            'game.bots.market.takers' => [0, 0],
            'game.bots.market.volatility_pct' => 0,
            'game.bots.market.jump_per_mille' => 0,
            'game.bots.market.float_gold' => 4000,
            'game.bots.market.silver_ratio_weight' => 0,
        ]);
        app(MarketService::class)->tick();

        $book = app(\App\Services\Game\ExchangeService::class)->book();
        $this->assertGreaterThanOrEqual(1, count($book['asks']), 'brokers keep resting sell supply on the book');
        $this->assertGreaterThan(180, $book['asks'][0]['price'], 'passive ask sits above best bid instead of dumping');
        $this->assertSame(0, ExchangeFill::count(), 'passive maker quotes do not dump into resting bids');
    }

    public function test_rich_wandering_bots_convert_excess_silver_into_gold(): void
    {
        $this->brokers(1000, 1_000_000);
        config(['game.bots.gold_price' => 150, 'game.bots.market.takers' => [0, 0], 'game.bots.market.float_gold' => 4000]);
        app(MarketService::class)->tick();

        $richBot = $this->player(['level' => 10, 'gold' => 50, 'silver' => 200_000], 'RichBot1');
        $richBot->user->forceFill(['is_bot' => true])->save();
        $beforeSilver = $richBot->silver;

        app(\App\Services\Game\BotService::class)->turn($richBot);

        $this->assertLessThan($beforeSilver, $richBot->fresh()->silver, 'rich wandering bot spent excess silver to buy gold');
    }

    public function test_surplus_gold_bots_sell_into_resting_bids_and_cancel_stale_low_bids(): void
    {
        $this->brokers(1000, 1_000_000);
        config([
            'game.bots.gold_price' => 150,
            'game.bots.market.takers' => [0, 0],
            'game.bots.market.float_gold' => 4000,
            'game.bots.market.silver_ratio_weight' => 0,
        ]);
        app(MarketService::class)->tick();

        // Give the bot a far-below-market resting bid so we verify it gets cancelled.
        $bot = $this->player(['level' => 10, 'gold' => 500, 'silver' => 5_000], 'GoldRichBot');
        $bot->user->forceFill(['is_bot' => true])->save();
        $staleBid = ExchangeOrder::create(['character_id' => $bot->id, 'side' => 'buy', 'price' => 50, 'quantity' => 10, 'remaining' => 10, 'status' => 'open']);

        $beforeGold = $bot->gold;
        app(\App\Services\Game\BotService::class)->turn($bot);

        $this->assertSame('cancelled', $staleBid->fresh()->status, 'far-off low bid is cancelled');
        $this->assertLessThan($beforeGold, $bot->fresh()->gold, 'surplus-gold bot sold into resting broker bids');
    }
}
