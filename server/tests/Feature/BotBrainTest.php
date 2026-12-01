<?php

namespace Tests\Feature;

use App\Models\AttackLog;
use App\Models\Auction;
use App\Models\Character;
use App\Models\ExchangeOrder;
use App\Models\Item;
use App\Services\Game\BotService;
use App\Services\Game\InventoryService;
use App\Services\Game\CharacterService;
use Tests\TestCase;

class BotBrainTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Deterministic turns: no hunting, no random trading unless a test turns it on.
        config(['game.bots' => array_merge(config('game.bots'), ['hunts' => 0, 'attack_pct' => 0, 'buy_auction_pct' => 0, 'exchange_pct' => 0, 'auction_pct' => 0])]);
    }

    private function bot(int $level = 10, array $stats = []): Character
    {
        $c = $this->player($stats + ['level' => $level, 'atk' => $level, 'def' => $level, 'silver' => 0], 'Botty'.$level);
        $c->user->forceFill(['is_bot' => true])->save();

        return $c->fresh(['user']);
    }

    private function weapon(int $rarity, int $maxReq): Item
    {
        return Item::where('slot', 1)->where('source', 'drop')->where('rarity', $rarity)->where('level_req', '<=', $maxReq)->orderByDesc('atk')->firstOrFail();
    }

    public function test_a_bot_wears_upgrades_and_sells_what_it_does_not_need(): void
    {
        $bot = $this->bot(20);
        $better = $this->weapon(3, 20);
        $worse = Item::where('slot', 3)->where('source', 'drop')->where('rarity', 1)->where('level_req', '<=', 1)->firstOrFail();
        app(CharacterService::class)->locked($bot, function ($c) use ($better, $worse) {
            app(InventoryService::class)->give($c, $better->id);
            app(InventoryService::class)->give($c, $worse->id);
        });

        $did = implode(', ', app(BotService::class)->turn($bot->fresh()));
        $this->assertStringContainsString('equipped', $did);
        $this->assertStringContainsString('sold', $did);
        $this->assertSame($better->id, $bot->fresh()->equipped()->where('slot', 1)->value('item_id'));
        $this->assertSame(0, $bot->inventory()->whereHas('item', fn ($q) => $q->where('use_action', 'Wear'))->whereColumn('quantity', '>', 'bound_quantity')->count(), 'no spare gear left');
        $this->assertGreaterThan(0, (int) $bot->fresh()->silver);
    }

    public function test_a_bot_lists_loot_on_the_auction_house(): void
    {
        config(['game.bots.auction_pct' => 100]);
        $bot = $this->bot(10, ['silver' => 5000]);
        $spare = Item::where('slot', 2)->where('source', 'drop')->where('rarity', 2)->where('level_req', '>', 60)->firstOrFail(); // can't wear it yet
        app(CharacterService::class)->locked($bot, fn ($c) => app(InventoryService::class)->give($c, $spare->id));
        app(BotService::class)->turn($bot->fresh());
        $a = Auction::open()->where('seller_id', $bot->id)->where('item_id', $spare->id)->firstOrFail();
        $this->assertGreaterThanOrEqual($spare->sellValue() * 2, $a->starting_bid);
        $this->assertGreaterThan($a->starting_bid, $a->buyout);
    }

    public function test_a_bot_buys_a_cheap_upgrade_from_the_auction_house(): void
    {
        config(['game.bots.buy_auction_pct' => 100]);
        $seller = $this->player(['silver' => 1000], 'Seller');
        $item = $this->weapon(2, 20);
        $this->give($seller, $item->name);
        $this->actingAsPlayer($seller)->postJson('/api/v1/auctions', ['item_id' => $item->id, 'quantity' => 1, 'starting_bid' => 5, 'buyout' => 20, 'hours' => 24])->assertCreated();

        $bot = $this->bot(20, ['silver' => 10_000]);
        $did = app(BotService::class)->turn($bot->fresh());
        $this->assertContains('bought at auction', $did);
        $this->assertSame($item->id, $bot->fresh()->equipped()->where('slot', 1)->value('item_id'));
    }

    public function test_a_bot_strikes_back_and_picks_fights_it_can_win(): void
    {
        $bot = $this->bot(10, ['atk' => 400, 'def' => 400, 'max_hp' => 3000, 'hp' => 3000]);
        $player = $this->player(['level' => 8, 'atk' => 5, 'def' => 5], 'Player');
        $this->actingAsPlayer($player)->postJson('/api/v1/players/'.$bot->name().'/attack')->assertOk();

        // Revenge even though the player is below its level.
        $this->assertContains('attacked', app(BotService::class)->turn($bot->fresh()));
        $this->assertTrue(AttackLog::where('attacker_id', $bot->id)->where('defender_id', $player->id)->exists());

        // Otherwise it goes for players at or above its level it can beat.
        config(['game.bots.attack_pct' => 100, 'game.bots.player_target_pct' => 100]);
        $peer = $this->player(['level' => 12, 'atk' => 5, 'def' => 5], 'Peer');
        Character::whereKey($bot->id)->update(['energy' => 100, 'hp' => 3000]);
        $this->assertContains('attacked', app(BotService::class)->turn($bot->fresh()));
        $this->assertTrue(AttackLog::where('attacker_id', $bot->id)->where('defender_id', $peer->id)->exists());

        // ...and leaves alone someone it would lose to.
        Character::whereKey($peer->id)->update(['shield_until' => now()->addHour()]);
        $this->player(['level' => 11, 'atk' => 5000, 'def' => 5000, 'max_hp' => 99999, 'hp' => 99999], 'Giant');
        Character::whereKey($bot->id)->update(['energy' => 100, 'hp' => 3000]);
        $this->assertNotContains('attacked', app(BotService::class)->turn($bot->fresh()));
    }

    public function test_a_bot_trades_gold_near_the_market_price(): void
    {
        config(['game.bots.exchange_pct' => 100]);
        $bot = $this->bot(10, ['gold' => 200, 'silver' => 50_000]);
        for ($i = 0; $i < 6; $i++) {
            app(BotService::class)->turn($bot->fresh());
        }
        $orders = ExchangeOrder::where('character_id', $bot->id)->get();
        $this->assertGreaterThanOrEqual(1, $orders->count());
        $this->assertLessThanOrEqual(2, $orders->where('status', 'open')->count());
        foreach ($orders as $o) {
            $ref = BotService::goldPrice();
            $o->side === 'sell' ? $this->assertGreaterThanOrEqual($ref, $o->price) : $this->assertLessThan($ref, $o->price);
        }
    }

    public function test_a_batch_of_bots_takes_turns_without_errors(): void
    {
        config(['game.bots' => array_merge(config('game.bots'), ['hunts' => 3, 'attack_pct' => 100, 'buy_auction_pct' => 100, 'exchange_pct' => 100, 'auction_pct' => 50])]);
        $this->artisan('game:seed-bots', ['count' => 8, 'min' => 5, 'max' => 15])->assertSuccessful();
        $this->player(['level' => 10], 'Human');
        $this->assertSame(8, app(BotService::class)->act());
        // A bot someone attacked goes first next time.
        $human = Character::whereHas('user', fn ($q) => $q->where('name', 'Human'))->first();
        $target = Character::whereHas('user', fn ($q) => $q->where('is_bot', true))->where('level', '>=', 10)->first();
        if ($target && app(\App\Services\Game\PvpService::class)->cannotAttack($human->fresh(), $target) === null) {
            app(\App\Services\Game\PvpService::class)->attack($human->fresh(), $target);
            $this->assertNotNull(AttackLog::where('defender_id', $target->id)->value('revenge_until'), 'bots get a revenge window');
        }
        $this->assertSame(1, app(BotService::class)->act(1));
        $this->assertSame(0, \App\Models\InventoryItem::whereIn('character_id', Character::whereHas('user', fn ($q) => $q->where('is_bot', true))->select('id'))
            ->whereHas('item', fn ($q) => $q->where('rarity', '>', 3))->count(), 'still nothing above Rare');
    }
}
