<?php

namespace Tests\Feature;

use App\Models\Auction;
use App\Models\Character;
use App\Models\Item;
use App\Services\Game\AuctionService;
use Tests\TestCase;

class AuctionTest extends TestCase
{
    private function listing(array $over = []): array
    {
        $seller = $this->player(['silver' => 1000], 'Seller');
        $item = $this->give($seller, 'Iron Sword');
        $res = $this->actingAsPlayer($seller)->postJson('/api/v1/auctions', $over + ['item_id' => $item->id, 'quantity' => 1, 'starting_bid' => 100, 'buyout' => 500, 'hours' => 24])->assertCreated();

        return [$seller, $item, Auction::findOrFail($res->json('auction.id'))];
    }

    public function test_listing_takes_the_item_and_fee(): void
    {
        [$seller, $item] = $this->listing();
        $this->assertSame(1000 - 25, (int) $seller->fresh()->silver);
        $this->assertSame(0, $seller->fresh()->quantityOf($item->id));
        $this->postJson('/api/v1/auctions', ['item_id' => Item::idByKey('key_cache'), 'quantity' => 1, 'starting_bid' => 1, 'buyout' => 5, 'hours' => 6])->assertUnprocessable();
        $this->postJson('/api/v1/auctions', ['item_id' => $item->id, 'quantity' => 1, 'starting_bid' => 500, 'buyout' => 100, 'hours' => 24])->assertUnprocessable();
    }

    public function test_outbid_players_are_refunded_and_buyout_pays_the_seller(): void
    {
        [$seller, $item, $a] = $this->listing();
        $b1 = $this->player(['silver' => 1000], 'BidderOne');
        $b2 = $this->player(['silver' => 1000], 'BidderTwo');
        $this->actingAsPlayer($b1)->postJson("/api/v1/auctions/{$a->id}/bid", ['amount' => 99])->assertUnprocessable();
        $this->postJson("/api/v1/auctions/{$a->id}/bid", ['amount' => 150])->assertOk()->assertJsonPath('auction.is_winning', true);
        $this->assertSame(850, (int) $b1->fresh()->silver);
        $this->actingAsPlayer($b2)->postJson("/api/v1/auctions/{$a->id}/bid", ['amount' => 150])->assertUnprocessable();
        $this->postJson("/api/v1/auctions/{$a->id}/buyout")->assertOk();
        $this->assertSame(1000, (int) $b1->fresh()->silver, 'outbid refunded');
        $this->assertSame(500, (int) $b2->fresh()->silver);
        $this->assertSame('sold', $a->fresh()->status);
        $this->postJson("/api/v1/auctions/{$a->id}/buyout")->assertUnprocessable();

        // The item and the silver wait in notifications until collected.
        $this->assertSame(0, $b2->fresh()->quantityOf($item->id));
        $this->assertSame(975, (int) $seller->fresh()->silver);
        $this->collectAll($b2);
        $this->assertSame(1, $b2->fresh()->quantityOf($item->id));
        $this->collectAll($seller);
        $this->assertSame(975 + 500, (int) $seller->fresh()->silver);
    }

    public function test_sellers_cannot_buy_their_own_and_can_cancel_without_bids(): void
    {
        [$seller, $item, $a] = $this->listing();
        $this->postJson("/api/v1/auctions/{$a->id}/buyout")->assertUnprocessable();
        $this->deleteJson("/api/v1/auctions/{$a->id}")->assertOk();
        $this->assertSame(1, $seller->fresh()->quantityOf($item->id));
        $this->assertSame('cancelled', $a->fresh()->status);
    }

    public function test_settle_pays_winning_bids_and_returns_unsold_items(): void
    {
        [$seller, $item, $a] = $this->listing();
        $buyer = $this->player(['silver' => 1000], 'Buyer');
        $this->actingAsPlayer($buyer)->postJson("/api/v1/auctions/{$a->id}/bid", ['amount' => 200])->assertOk();
        $this->actingAsPlayer($seller);
        $sword2 = $this->give($seller, 'Iron Axe');
        $this->postJson('/api/v1/auctions', ['item_id' => $sword2->id, 'quantity' => 1, 'starting_bid' => 10, 'buyout' => 20, 'hours' => 6])->assertCreated();
        Auction::query()->update(['ends_at' => now()->subMinute()]);
        $this->assertSame(2, app(AuctionService::class)->settle());
        $this->assertSame(0, $buyer->fresh()->quantityOf($item->id));
        $this->assertSame(0, $seller->fresh()->quantityOf($sword2->id));
        $this->collectAll($buyer);
        $this->assertSame(1, $buyer->fresh()->quantityOf($item->id));
        $this->assertSame(2, $this->collectAll($seller), 'the sale silver and the unsold axe');
        $this->assertSame(1, $seller->fresh()->quantityOf($sword2->id));
        $this->assertSame(1, $seller->fresh()->quantityOf($sword2->id));
        $this->assertSame(1000 - 25 - 1 + 200, (int) $seller->fresh()->silver);
    }

    public function test_search_filters_and_sorts(): void
    {
        [$seller] = $this->listing();
        $potion = $this->give($seller, 'potion_hp', 3);
        $this->postJson('/api/v1/auctions', ['item_id' => $potion->id, 'quantity' => 3, 'starting_bid' => 5, 'buyout' => 50, 'hours' => 6])->assertCreated();
        $viewer = $this->player([], 'Viewer');
        $this->actingAsPlayer($viewer);
        $this->getJson('/api/v1/auctions')->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson('/api/v1/auctions?q=iron')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.item.name', 'Iron Sword');
        $this->getJson('/api/v1/auctions?q=%25')->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/auctions?slot=5')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/auctions?sort=price_asc')->assertJsonPath('data.0.buyout', 50);
        $this->getJson('/api/v1/auctions?usable=1')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/auctions?sort=DROP')->assertJsonValidationErrors('sort');
    }

    public function test_starter_pack_crates_and_keys_are_bound(): void
    {
        $c = $this->player(['silver' => 1000], 'Newbie');
        $crate = Item::byKey('crate_hunter');
        $inv = collect($this->actingAsPlayer($c)->getJson('/api/v1/inventory')->json('items'))->keyBy('item.key');
        $this->assertSame(2, $inv['crate_hunter']['bound']);
        $this->assertSame(0, $inv['crate_hunter']['tradeable']);
        $this->assertSame(2, $inv['key_cache']['bound']);

        $sell = fn (int $qty) => $this->postJson('/api/v1/auctions', ['item_id' => $crate->id, 'quantity' => $qty, 'starting_bid' => 10, 'buyout' => 20, 'hours' => 6]);
        $sell(1)->assertUnprocessable()->assertJsonPath('message', 'Starter pack items are bound to you and cannot be sold or traded.');

        // A crate found later is sellable; the bound ones still are not.
        $this->give($c, 'crate_hunter');
        $sell(2)->assertUnprocessable()->assertJsonPath('message', 'Only 1 of these can be sold or traded. Starter pack items are bound to you.');
        $sell(1)->assertCreated();
        $row = $c->inventory()->where('item_id', $crate->id)->first();
        $this->assertSame([2, 2], [$row->quantity, $row->bound_quantity]);
    }

    public function test_opening_crates_uses_bound_copies_first(): void
    {
        $c = $this->player([], 'Opener');
        $crate = Item::byKey('crate_hunter');
        $this->give($c, 'crate_hunter'); // 2 bound + 1 found
        $this->actingAsPlayer($c)->postJson("/api/v1/crates/{$crate->id}/open")->assertOk();
        $row = $c->inventory()->where('item_id', $crate->id)->first();
        $this->assertSame([2, 1], [$row->quantity, $row->bound_quantity]);
        $keys = $c->inventory()->where('item_id', Item::idByKey('key_cache'))->first();
        $this->assertSame([1, 1], [$keys->quantity, $keys->bound_quantity]);
    }

    /** Collects everything in $c's notifications. Returns how many parcels. */
    private function collectAll(Character $c): int
    {
        return $this->actingAsPlayer($c)->postJson('/api/v1/notifications/collect')->assertOk()->json('collected');
    }

    private function potions(int $qty = 10, int $start = 50, int $buyout = 100): array
    {
        $seller = $this->player(['silver' => 1000], 'Alchemist');
        $potion = $this->give($seller, 'potion_hp', $qty);
        $res = $this->actingAsPlayer($seller)->postJson('/api/v1/auctions', ['item_id' => $potion->id, 'quantity' => $qty, 'starting_bid' => $start, 'buyout' => $buyout, 'hours' => 24])->assertCreated();

        return [$seller, $potion, Auction::findOrFail($res->json('auction.id'))];
    }

    public function test_consumables_can_be_bought_a_few_at_a_time(): void
    {
        [$seller, $potion, $a] = $this->potions();
        $buyer = $this->player(['silver' => 1000], 'Thirsty');
        $had = $buyer->quantityOf($potion->id);
        $this->actingAsPlayer($buyer)->getJson("/api/v1/auctions/{$a->id}")->assertJsonPath('data.splittable', true);
        $this->postJson("/api/v1/auctions/{$a->id}/buyout", ['quantity' => 11])->assertUnprocessable();
        $this->postJson("/api/v1/auctions/{$a->id}/buyout", ['quantity' => 3])->assertOk()
            ->assertJsonPath('auction.quantity', 3)->assertJsonPath('auction.buyout', 30)->assertJsonPath('auction.status', 'sold');
        $this->assertSame(970, (int) $buyer->fresh()->silver);

        $a->refresh();
        $this->assertSame(['open', 7, 70, 35], [$a->status, (int) $a->quantity, (int) $a->buyout, (int) $a->starting_bid], 'the rest stays on sale at the same price each');

        // Rounded up: 1 of 7 at 70 costs 10.
        $this->postJson("/api/v1/auctions/{$a->id}/buyout", ['quantity' => 1])->assertOk()->assertJsonPath('auction.buyout', 10);
        $this->postJson("/api/v1/auctions/{$a->id}/buyout")->assertOk()->assertJsonPath('auction.quantity', 6)->assertJsonPath('auction.buyout', 60);
        $this->assertSame('sold', $a->fresh()->status);
        $this->assertSame(900, (int) $buyer->fresh()->silver);

        $this->assertSame(3, $this->collectAll($buyer));
        $this->assertSame($had + 10, $buyer->fresh()->quantityOf($potion->id));
        $this->assertSame(3, $this->collectAll($seller));
        $this->assertSame(1000 - 5 + 100, (int) $seller->fresh()->silver);
        $history = $this->getJson('/api/v1/auctions/mine')->json('history');
        $sold = array_column($history, 'quantity');
        sort($sold);
        $this->assertSame([1, 3, 6], $sold, 'each part sale shows in the history');
    }

    public function test_a_standing_bid_shrinks_with_a_partial_buy(): void
    {
        [$seller, , $a] = $this->potions();
        $bidder = $this->player(['silver' => 1000], 'Bidder');
        $this->actingAsPlayer($bidder)->postJson("/api/v1/auctions/{$a->id}/bid", ['amount' => 80])->assertOk();
        $this->actingAsPlayer($this->player(['silver' => 1000], 'Quick'))->postJson("/api/v1/auctions/{$a->id}/buyout", ['quantity' => 5])->assertOk();
        $a->refresh();
        $this->assertSame([5, 50, 40, $bidder->id], [(int) $a->quantity, (int) $a->buyout, (int) $a->current_bid, $a->high_bidder_id]);
        $this->assertSame(1000 - 40, (int) $bidder->fresh()->silver, 'half the bid came back');
        $notices = $this->actingAsPlayer($bidder)->getJson('/api/v1/notifications');
        $this->assertStringContainsString('Your bid now covers the 5 left at 40 silver', $notices->json('notifications.0.text'));
        $this->assertNull($notices->json('notifications.0.parcel'), 'nothing to collect');
        $this->assertSame(0, $notices->json('to_collect'));

        // A bid placed against the old lot size is turned away instead of buying fewer than shown.
        $late = $this->player(['silver' => 1000], 'Late');
        $this->actingAsPlayer($late)->postJson("/api/v1/auctions/{$a->id}/bid", ['amount' => 45, 'quantity' => 10])->assertUnprocessable();
        $this->postJson("/api/v1/auctions/{$a->id}/bid", ['amount' => 45, 'quantity' => 5])->assertOk();
    }

    public function test_only_consumables_can_be_bought_partially(): void
    {
        $seller = $this->player(['silver' => 1000], 'Smith');
        $sword = $this->give($seller, 'Iron Sword', 2);
        $a = $this->actingAsPlayer($seller)->postJson('/api/v1/auctions', ['item_id' => $sword->id, 'quantity' => 2, 'starting_bid' => 10, 'buyout' => 100, 'hours' => 24])->json('auction.id');
        $this->actingAsPlayer($this->player(['silver' => 1000], 'Shopper'))->postJson("/api/v1/auctions/{$a}/buyout", ['quantity' => 1])
            ->assertUnprocessable()->assertJsonPath('message', 'Only consumables can be bought a few at a time. Buy the whole lot.');
        $this->postJson("/api/v1/auctions/{$a}/buyout", ['quantity' => 2])->assertOk();

        // Too cheap to split: 1 of 3 for a buyout of 2 would leave nothing to sell.
        [, , $cheap] = $this->potions(3, 1, 2);
        $this->postJson("/api/v1/auctions/{$cheap->id}/buyout", ['quantity' => 1])->assertUnprocessable();
    }

    public function test_sales_arrive_as_notifications_to_collect_once(): void
    {
        [$seller, $item, $a] = $this->listing();
        $buyer = $this->player(['silver' => 1000], 'Buyer');
        $this->actingAsPlayer($buyer)->postJson("/api/v1/auctions/{$a->id}/buyout")->assertOk();

        $r = $this->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('to_collect', 1);
        $note = $r->json('notifications.0');
        $this->assertStringContainsString('You bought Iron Sword for 500 silver', $note['text']);
        $this->assertSame(['silver' => 0, 'quantity' => 1, 'collected' => false], array_intersect_key($note['parcel'], array_flip(['silver', 'quantity', 'collected'])));
        $this->assertSame('Iron Sword', $note['parcel']['item']['name']);

        $p = $note['parcel']['id'];
        $this->actingAsPlayer($seller)->postJson("/api/v1/notifications/parcels/{$p}/collect")->assertUnprocessable();
        $seen = $this->getJson('/api/v1/notifications')->json('notifications.0');
        $this->assertSame(500, $seen['parcel']['silver']);
        $this->assertStringContainsString('Your Iron Sword sold to Buyer for 500 silver', $seen['text']);

        $this->actingAsPlayer($buyer)->postJson("/api/v1/notifications/parcels/{$p}/collect")->assertOk()->assertJsonPath('collected', 1);
        $this->postJson("/api/v1/notifications/parcels/{$p}/collect")->assertUnprocessable();
        $this->assertSame(1, $buyer->fresh()->quantityOf($item->id));
        $this->getJson('/api/v1/notifications')->assertJsonPath('to_collect', 0)->assertJsonPath('notifications.0.parcel.collected', true);
    }

    public function test_uncollected_notices_outlast_the_list_and_chat_pruning(): void
    {
        [$seller, , $a] = $this->listing();
        $this->actingAsPlayer($this->player(['silver' => 1000], 'Buyer'))->postJson("/api/v1/auctions/{$a->id}/buyout")->assertOk();
        $chat = app(\App\Services\Game\ChatService::class);
        for ($i = 0; $i < 45; $i++) {
            $chat->notify($seller->user, "Notice $i");
        }
        \App\Models\ChatMessage::query()->update(['created_at' => now()->subYear()]);
        $chat->prune();
        $notes = $this->actingAsPlayer($seller)->getJson('/api/v1/notifications')->json('notifications');
        $this->assertCount(1, $notes, 'only the notice with silver waiting survives pruning');
        $this->assertSame(500, $notes[0]['parcel']['silver']);
    }

    /** Lists $item directly (no fees), for search tests. */
    private function rawListing(int $sellerId, string $item, int $qty, int $buyout, array $over = []): Auction
    {
        return Auction::create($over + [
            'seller_id' => $sellerId, 'item_id' => Item::where('name', $item)->value('id'), 'quantity' => $qty,
            'starting_bid' => 1, 'buyout' => $buyout, 'ends_at' => now()->addDay(),
        ]);
    }

    public function test_item_search_shows_each_item_once_with_its_cheapest_price_each(): void
    {
        $seller = $this->player([], 'Merchant');
        $this->rawListing($seller->id, 'Iron Sword', 1, 500);
        $this->rawListing($seller->id, 'Iron Sword', 4, 1200);            // 300 each: the cheapest
        $this->rawListing($seller->id, 'Iron Sword', 2, 900, ['plus' => 3]);
        $this->rawListing($seller->id, 'Iron Sword', 1, 10, ['status' => 'sold']);              // closed: ignored
        $this->rawListing($seller->id, 'Iron Sword', 1, 10, ['ends_at' => now()->subMinute()]); // ended: ignored
        $this->rawListing($seller->id, 'Bronze Mail', 1, 250);

        $rows = $this->actingAsPlayer($this->player([], 'Shopper'))->getJson('/api/v1/auctions/items')->assertOk()->assertJsonPath('meta.total', 2)->json('data');
        $this->assertSame(['Bronze Mail', 'Iron Sword'], array_column(array_column($rows, 'item'), 'name'), 'cheapest each first');
        $sword = $rows[1];
        $this->assertSame([3, 7, 300, 500], [$sword['listings'], $sword['quantity'], $sword['lowest_unit_buyout'], $sword['lowest_buyout']]);
        $this->assertSame(['min' => 0, 'max' => 3], $sword['plus']);

        $this->getJson('/api/v1/auctions/items?q=sword')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.item.name', 'Iron Sword');
        $this->getJson('/api/v1/auctions/items?sort=price_desc')->assertJsonPath('data.0.item.name', 'Iron Sword');
        $this->getJson('/api/v1/auctions/items?sort=available')->assertJsonPath('data.0.quantity', 7);
        $this->getJson('/api/v1/auctions/items?sort=bogus')->assertUnprocessable();
        // The flat search (used by the Discord bot) still lists every open auction.
        $this->getJson('/api/v1/auctions')->assertJsonPath('meta.total', 4);
    }

    public function test_an_items_listings_show_every_sell_order_cheapest_each_first(): void
    {
        $seller = $this->player([], 'Merchant');
        $this->rawListing($seller->id, 'Iron Sword', 1, 500);
        $cheap = $this->rawListing($seller->id, 'Iron Sword', 4, 1200);
        $this->rawListing($seller->id, 'Iron Sword', 2, 900, ['plus' => 3]);
        $this->rawListing($seller->id, 'Iron Sword', 1, 10, ['status' => 'expired']);
        $this->rawListing($seller->id, 'Bronze Mail', 1, 250);
        $sword = Item::where('name', 'Iron Sword')->value('id');

        $res = $this->actingAsPlayer($this->player([], 'Shopper'))->getJson("/api/v1/auctions/items/{$sword}")->assertOk()->assertJsonPath('item.name', 'Iron Sword');
        $this->assertSame([300, 450, 500], array_map('intval', array_column($res->json('listings'), 'unit_buyout')));
        $this->assertSame($cheap->id, $res->json('listings.0.id'));
        $this->assertSame('Iron Sword +3', $res->json('listings.1.item.name').' +'.$res->json('listings.1.item.plus'));
        $this->getJson('/api/v1/auctions/items/999999')->assertNotFound();
    }
}
