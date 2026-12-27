<?php

namespace Tests\Feature;

use App\Models\Expedition;
use App\Models\Item;
use App\Services\Game\ExpeditionService;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ExpeditionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::put('exchange.fair_price', 200, now()->addDay()); // 1 gold = 200 silver here
    }

    public function test_costs_are_fifty_gold_an_hour_with_discounts_for_long_trips(): void
    {
        $this->assertSame(25, ExpeditionService::goldCost(30));
        $this->assertSame(50, ExpeditionService::goldCost(60));
        $this->assertSame(200, ExpeditionService::goldCost(240));
        $this->assertSame(360, ExpeditionService::goldCost(480), '8 hours: 400 less 10%');
        $this->assertSame(480, ExpeditionService::goldCost(720), '12 hours: 600 less 20%');
        $this->assertSame(900, ExpeditionService::goldCost(1440), '24 hours: 1200 less 25%');

        $c = $this->player(['level' => 10]);
        $r = $this->actingAsPlayer($c)->getJson('/api/v1/expedition')->assertOk();
        $this->assertSame(config('game.pets.mission_minutes'), array_column($r->json('durations'), 'minutes'), 'the same lengths as pet missions');
        $this->assertSame(10_000, $r->json('durations.1.silver'), '50 gold at 200 silver each');
        $this->assertNull($r->json('cannot_start'));
    }

    public function test_an_expedition_locks_combat_shields_from_attack_and_pays_out_on_return(): void
    {
        $c = $this->player(['level' => 20, 'gold' => 1000, 'energy' => 100, 'silver' => 0]);
        $rival = $this->player(['level' => 20, 'energy' => 100], 'Rival');
        $this->actingAsPlayer($c)->postJson('/api/v1/expedition', ['minutes' => 45])->assertUnprocessable();
        $r = $this->postJson('/api/v1/expedition', ['minutes' => 480, 'currency' => 'gold'])->assertCreated();
        $this->assertSame(640, (int) $c->fresh()->gold);
        $this->assertNotNull($r->json('character.expedition_until'));

        // Combat and training are closed; the economy is open.
        $this->postJson('/api/v1/hunt/search')->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'expedition'));
        $this->postJson('/api/v1/training', ['stat' => 'atk'])->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'expedition'));
        $this->postJson('/api/v1/players/Rival/attack')->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'expedition'));
        $this->getJson('/api/v1/shop')->assertOk();
        $this->getJson('/api/v1/alchemy')->assertOk();
        $this->postJson('/api/v1/expedition', ['minutes' => 60])->assertUnprocessable();

        // Nobody can attack you while you're away.
        $this->actingAsPlayer($rival)->postJson('/api/v1/players/'.$c->name().'/attack')->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'away on an expedition'));

        // Not back yet.
        $this->actingAsPlayer($c)->postJson('/api/v1/expedition/home')->assertUnprocessable();

        $this->travel(481)->minutes();
        $this->assertFalse($c->fresh()->onExpedition(), 'free to act once the time is up');
        $home = $this->postJson('/api/v1/expedition/home')->assertOk();
        $this->assertGreaterThan(0, $home->json('rewards.silver'));
        $this->assertGreaterThan(0, $home->json('rewards.xp'));
        $reagents = Item::where('slot', 10)->pluck('id')->all();
        $found = array_intersect(array_map('intval', array_keys($home->json('rewards.items'))), $reagents);
        $this->assertNotEmpty($found, 'came back with reagents');
        $this->assertSame('returned', Expedition::first()->status);
        $this->assertNull($c->fresh()->expedition_until);
        $this->postJson('/api/v1/expedition/home')->assertUnprocessable();
    }

    public function test_paying_in_silver_uses_the_exchange_price_and_coming_home_early_keeps_half(): void
    {
        $c = $this->player(['level' => 10, 'silver' => 100_000]);
        $this->actingAsPlayer($c)->postJson('/api/v1/expedition', ['minutes' => 240, 'currency' => 'silver'])->assertCreated();
        $this->assertSame(100_000 - 200 * 200, (int) $c->fresh()->silver);

        $this->travel(120)->minutes();
        $r = $this->postJson('/api/v1/expedition/home', ['early' => true])->assertOk();
        $this->assertTrue($r->json('rewards.recalled'));
        $this->assertSame(120, $r->json('rewards.minutes'));
        $this->assertSame('recalled', Expedition::first()->status);
        $this->assertFalse($c->fresh()->onExpedition());
        $this->postJson('/api/v1/hunt/search')->assertOk();
    }

    public function test_you_cannot_set_off_mid_fight_or_without_the_money(): void
    {
        $c = $this->player(['level' => 10, 'gold' => 10]);
        $this->actingAsPlayer($c)->postJson('/api/v1/expedition', ['minutes' => 60])->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, '50 gold'));
        $c->forceFill(['gold' => 100])->save();
        $this->face($c, \App\Models\Enemy::where('level', '<=', 10)->firstOrFail());
        $this->postJson('/api/v1/expedition', ['minutes' => 60])->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'hunt'));
        $this->assertSame(100, (int) $c->fresh()->gold);
    }

    public function test_long_expeditions_find_rarer_reagents(): void
    {
        $svc = app(ExpeditionService::class);
        $rarity = fn (array $items) => collect($items)->keys()->map(fn ($id) => Item::find($id))->filter(fn ($i) => $i->slot === 10)->max('rarity') ?? 0;
        $short = $long = 0;
        for ($i = 0; $i < 40; $i++) {
            $short = max($short, $rarity($svc->rewards(70, 60)['items']));
            $long = max($long, $rarity($svc->rewards(70, 1440)['items']));
        }
        $this->assertGreaterThanOrEqual(4, $long, 'a day away finds Epic or better reagents');
        $this->assertLessThan(5, $short, 'Legendary reagents need a long trip');
    }
}
