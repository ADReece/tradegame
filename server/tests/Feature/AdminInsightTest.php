<?php

namespace Tests\Feature;

use App\Models\BotTurn;
use App\Models\CrateOpening;
use App\Models\EconomySnapshot;
use App\Models\Item;
use App\Models\Raid;
use App\Services\Game\BotService;
use App\Services\Game\CrateService;
use App\Services\Game\InsightService;
use Tests\TestCase;

class AdminInsightTest extends TestCase
{
    private function admin()
    {
        $a = $this->player([], 'boss');
        $a->user->forceFill(['is_admin' => true])->save();

        return $a;
    }

    /** Fake history for the Hunter's Cache: $perRarity pulls, all on the first item of each rarity unless $spread. */
    private function pulls(array $perRarity, bool $spread): void
    {
        $c = $this->player([], 'puller');
        $crate = Item::byKey('crate_hunter');
        foreach ($perRarity as $r => $n) {
            $pool = app(CrateService::class)->pool(1, $r)->values();
            for ($i = 0; $i < $n; $i++) {
                CrateOpening::create(['character_id' => $c->id, 'crate_item_id' => $crate->id, 'item_id' => $pool[$spread ? $i % $pool->count() : 0]->id, 'rarity' => $r]);
            }
        }
    }

    public function test_fair_crate_history_is_not_flagged(): void
    {
        $this->pulls([2 => 700, 3 => 220, 4 => 60, 5 => 16, 6 => 4], spread: true);
        $res = $this->actingAs($this->admin()->user, 'web')->getJson('/api/v1/admin/insights/crates')->assertOk();
        $hunter = collect($res->json('crates'))->firstWhere('crate', Item::byKey('crate_hunter')->name);
        $this->assertSame(1000, $hunter['openings']);
        $this->assertFalse($hunter['flag']);
        $this->assertGreaterThan(0.5, $hunter['p']);
        $this->assertFalse(collect($hunter['rarities'])->contains('items_flag', true));
        $this->assertEquals(1.6, collect($hunter['rarities'])->firstWhere('rarity', 5)['actual_pct']);
    }

    public function test_a_rigged_crate_is_flagged_by_rarity_and_by_item(): void
    {
        // Far too many Legendaries, and every Uncommon is the same item.
        $this->pulls([2 => 500, 3 => 200, 4 => 60, 5 => 80, 6 => 4], spread: false);
        $hunter = collect(app(InsightService::class)->crates(0, 'all')['crates'])->firstWhere('tier', 1);
        $this->assertTrue($hunter['flag']);
        $this->assertLessThan(0.001, $hunter['p']);
        $leg = collect($hunter['rarities'])->firstWhere('rarity', 5);
        $this->assertGreaterThan(10, $leg['z']);
        $this->assertTrue(collect($hunter['rarities'])->firstWhere('rarity', 2)['items_flag']);
    }

    public function test_economy_levelling_and_bot_pages_load_with_live_data(): void
    {
        $this->player(['silver' => 5000, 'gold' => 7, 'level' => 12], 'rich');
        $bot = $this->player(['level' => 10], 'Botty');
        $bot->user->forceFill(['is_bot' => true])->save();
        app(BotService::class)->act(5);
        $this->assertGreaterThan(0, BotTurn::count(), 'bot turns are recorded');
        app(InsightService::class)->snapshot();
        $this->assertSame(1, EconomySnapshot::count());

        $admin = $this->admin();
        $eco = $this->actingAs($admin->user, 'web')->getJson('/api/v1/admin/insights/economy')->assertOk();
        $this->assertSame('rich', $eco->json('richest.0.name'));
        $this->assertCount(1, $eco->json('history'));
        $this->assertGreaterThanOrEqual(1, $eco->json('now.bots.players'));

        $lv = $this->getJson('/api/v1/admin/insights/levelling')->assertOk();
        $this->assertSame('rich', $lv->json('players.0.name'));
        $this->assertNotEmpty($lv->json('curve'));
        $this->assertSame(1, collect($lv->json('levels'))->firstWhere('level', 10)['bots']);

        $bots = $this->getJson('/api/v1/admin/insights/bots')->assertOk();
        $this->assertGreaterThan(0, $bots->json('turns'));
        $this->assertSame('Botty', $bots->json('recent.0.name'));
    }

    public function test_admins_can_summon_start_and_end_bosses(): void
    {
        $this->player(['level' => 15, 'last_seen_at' => now()]);
        $admin = $this->admin();
        $this->actingAs($admin->user, 'web')->postJson('/api/v1/admin/raids/world')->assertOk()->assertJsonPath('live.0.kind', 'world');
        $this->postJson('/api/v1/admin/raids/world')->assertUnprocessable();
        $first = Raid::where('kind', 'world')->where('status', 'active')->first();
        $this->postJson('/api/v1/admin/raids/world', ['replace' => true])->assertOk();
        $this->assertSame('expired', $first->fresh()->status);
        $this->assertSame(1, Raid::where('kind', 'world')->where('status', 'active')->count());

        $res = $this->postJson('/api/v1/admin/raids/event', ['kind' => 'weekly', 'minutes' => 30])->assertOk();
        $weekly = Raid::where('kind', 'weekly')->where('status', 'active')->firstOrFail();
        $this->assertSame(30, (int) $weekly->starts_at->diffInMinutes($weekly->ends_at));
        $this->postJson('/api/v1/admin/raids/event', ['kind' => 'weekly'])->assertUnprocessable();
        $this->postJson('/api/v1/admin/raids/event', ['kind' => 'nonsense'])->assertUnprocessable();

        $this->postJson("/api/v1/admin/raids/{$weekly->id}/end")->assertOk();
        $this->assertSame('expired', $weekly->fresh()->status);
        $this->assertCount(2, $this->getJson('/api/v1/admin/raids')->json('recent'));
        $this->assertDatabaseHas('admin_actions', ['action' => 'summon world boss']);
        $this->assertDatabaseHas('admin_actions', ['action' => 'start raid']);
        $this->assertDatabaseHas('admin_actions', ['action' => 'end raid']);
    }

    public function test_players_cannot_see_insights_or_trigger_raids(): void
    {
        $this->actingAsPlayer($this->player());
        foreach (['crates', 'economy', 'levelling', 'bots'] as $page) {
            $this->getJson("/api/v1/admin/insights/$page")->assertForbidden();
        }
        $this->postJson('/api/v1/admin/raids/world')->assertForbidden();
    }
}
