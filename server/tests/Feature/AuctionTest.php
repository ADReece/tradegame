<?php

namespace Tests\Feature;

use App\Models\Auction;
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
        $this->assertSame(975 + 500, (int) $seller->fresh()->silver);
        $this->assertSame(1, $b2->fresh()->quantityOf($item->id));
        $this->assertSame('sold', $a->fresh()->status);
        $this->postJson("/api/v1/auctions/{$a->id}/buyout")->assertUnprocessable();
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
        $this->assertSame(1, $buyer->fresh()->quantityOf($item->id));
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
}
