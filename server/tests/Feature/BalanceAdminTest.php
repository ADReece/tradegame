<?php

namespace Tests\Feature;

use App\Game\BalanceSettings;
use App\Octane\RefreshBalanceSettings;
use App\Models\AdminAction;
use App\Models\Item;
use Illuminate\Http\Request;
use Laravel\Octane\Events\RequestReceived;
use Tests\TestCase;

class BalanceAdminTest extends TestCase
{
    private function admin()
    {
        $a = $this->player([], 'boss');
        $a->user->forceFill(['is_admin' => true])->save();

        return $a;
    }

    public function test_players_cannot_reach_the_balance_editor_or_simulator(): void
    {
        $p = $this->player();
        $this->actingAs($p->user, 'web')->getJson('/api/v1/admin/balance')->assertForbidden();
        $this->postJson('/api/v1/admin/simulate', ['scenario' => 'crates', 'params' => [], 'runs' => 10, 'sides' => ['live']])->assertForbidden();
    }

    public function test_a_draft_is_validated_published_applied_and_reverted(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin->user, 'web');

        $this->putJson('/api/v1/admin/balance/draft', ['values' => ['potion_drop_pct' => 500]])->assertUnprocessable()->assertJsonValidationErrors('potion_drop_pct');
        $this->putJson('/api/v1/admin/balance/draft', ['values' => ['nope' => 1]])->assertUnprocessable();
        $this->putJson('/api/v1/admin/balance/draft', ['values' => ['loot_chance' => [1 => 0.5]]])->assertUnprocessable();
        $this->putJson('/api/v1/admin/balance/draft', ['values' => ['hunt_combat.variance' => [130, 70]]])->assertUnprocessable()->assertJsonValidationErrors('hunt_combat.variance');
        $this->putJson('/api/v1/admin/balance/draft', ['values' => ['reforge.odds' => array_map(fn () => 0, config('game.reforge.odds'))]])->assertUnprocessable()->assertJsonValidationErrors('reforge.odds');
        $this->putJson('/api/v1/admin/balance/draft', ['values' => ['pity_threshold' => 1]])->assertUnprocessable();

        $loot = config('game.loot_chance');
        $loot[5] = 0.9;
        $this->putJson('/api/v1/admin/balance/draft', ['values' => ['potion_drop_pct' => 30, 'loot_chance' => $loot, 'pity_threshold' => 40]])
            ->assertOk()->assertJsonPath('draft.potion_drop_pct', 30)->assertJsonPath('live.potion_drop_pct', 12);
        $this->assertSame(12, config('game.potion_drop_pct'), 'a draft is not live');

        $this->postJson('/api/v1/admin/balance/publish', ['note' => 'More potions'])->assertOk()
            ->assertJsonPath('draft', null)->assertJsonPath('live.potion_drop_pct', 30)->assertJsonPath('versions.0.note', 'More potions');
        $this->assertSame(30, config('game.potion_drop_pct'));
        $this->assertEqualsWithDelta(0.9, config('game.loot_chance')[5], 1e-9);
        $this->assertEqualsWithDelta(0.2, config('game.loot_chance')[1], 1e-9);
        $action = AdminAction::where('action', 'balance_publish')->sole();
        $this->assertSame(['loot_chance', 'potion_drop_pct'], collect($action->details['changed'])->sort()->values()->all());
        $first = $action->details['version'];

        // Publish another change, then revert to the first by restoring it into a draft.
        $this->putJson('/api/v1/admin/balance/draft', ['values' => ['potion_drop_pct' => 5]])->assertOk();
        $this->postJson('/api/v1/admin/balance/publish')->assertOk();
        $this->assertSame(5, config('game.potion_drop_pct'));
        $this->assertEqualsWithDelta(0.8, config('game.loot_chance')[5], 1e-9, 'untouched settings fall back to the file');
        $this->postJson("/api/v1/admin/balance/versions/$first/restore")->assertOk()->assertJsonPath('draft.potion_drop_pct', 30);
        $this->postJson('/api/v1/admin/balance/publish')->assertOk();
        $this->assertSame(30, config('game.potion_drop_pct'));
    }

    public function test_new_app_instances_load_the_live_version(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin->user, 'web')->putJson('/api/v1/admin/balance/draft', ['values' => ['pity_threshold' => 25]])->assertOk();
        $this->postJson('/api/v1/admin/balance/publish')->assertOk();

        config(['game.pity_threshold' => 40]);
        app()->forgetInstance('balance.applied');
        BalanceSettings::boot();
        $this->assertSame(25, config('game.pity_threshold'));
    }

    public function test_long_lived_octane_workers_pick_up_a_published_version_per_request(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin->user, 'web')->putJson('/api/v1/admin/balance/draft', ['values' => ['pity_threshold' => 25]])->assertOk();
        $this->postJson('/api/v1/admin/balance/publish')->assertOk();

        // A worker that booted before the publish still holds the old version.
        $worker = app();
        config(['game.pity_threshold' => 40]);
        $worker->instance('balance.applied', -1);

        // Octane clones the worker per request and gives the clone its own config.
        $sandbox = clone $worker;
        $sandbox->instance('config', clone $worker['config']);

        (new RefreshBalanceSettings)->handle(new RequestReceived($worker, $sandbox, Request::create('/api/v1/me')));
        $this->assertSame(25, $sandbox['config']->get('game.pity_threshold'));
        $this->assertSame(25, $worker['config']->get('game.pity_threshold'));
    }

    public function test_content_preview_changes_nothing_and_recalculate_applies_item_stats(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin->user, 'web');
        $mult = config('game.item_rarity_mult');
        $mult[1] = 2.0;
        $this->putJson('/api/v1/admin/balance/draft', ['values' => ['item_rarity_mult' => $mult]])->assertOk();
        $this->postJson('/api/v1/admin/balance/publish')->assertOk();

        $sword = Item::where('rarity', 1)->where('slot', 1)->where('source', 'drop')->where('level_req', '>=', 10)->first();
        $before = $sword->atk;
        $preview = $this->getJson('/api/v1/admin/balance/content-preview')->assertOk()->json();
        $this->assertGreaterThan(0, $preview['items_changed']);
        $this->assertSame($before, $sword->fresh()->atk, 'the preview rolls back');

        $this->postJson('/api/v1/admin/balance/recalculate')->assertOk();
        $this->assertGreaterThan($before, $sword->fresh()->atk);
    }

    public function test_simulations_are_reproducible_and_compare_settings(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin->user, 'web');
        $this->putJson('/api/v1/admin/balance/draft', ['values' => ['pity_threshold' => 10]])->assertOk();

        $body = ['scenario' => 'crates', 'params' => ['level' => 70, 'tier' => 1], 'runs' => 2000, 'seed' => 7, 'sides' => ['live', 'draft']];
        $a = $this->postJson('/api/v1/admin/simulate', $body)->assertOk()->json();
        $b = $this->postJson('/api/v1/admin/simulate', $body)->assertOk()->json();
        $this->assertSame($a, $b);
        $live = $a['sides'][0]['metrics']['Opens per Legendary or better'];
        $draft = $a['sides'][1]['metrics']['Opens per Legendary or better'];
        $this->assertLessThanOrEqual(10, $draft);
        $this->assertGreaterThan($draft, $live);

        foreach (['hunt' => ['level' => 20, 'gear_rarity' => 2, 'plus' => 3], 'workshop' => ['rarity' => 5, 'target' => 10], 'reforge' => ['rarity' => 4, 'min_suffix' => 5], 'raids' => ['weekly' => true], 'training' => ['level' => 30]] as $scenario => $params) {
            $r = $this->postJson('/api/v1/admin/simulate', ['scenario' => $scenario, 'params' => $params, 'runs' => 300, 'sides' => ['default']])->assertOk()->json();
            $this->assertNotEmpty($r['sides'][0]['metrics'], $scenario);
        }

        $sweep = $this->postJson('/api/v1/admin/simulate', ['scenario' => 'raids', 'params' => [], 'runs' => 1000, 'seed' => 1, 'sides' => ['live'], 'sweep' => ['path' => 'raids.legendary_per_mille', 'values' => [0, 1000]]])->assertOk()->json();
        $this->assertSame(0, (int) $sweep['sides'][0]['metrics']['Legendaries per 1,000 clears']);
        $this->assertSame(1000, (int) $sweep['sides'][1]['metrics']['Legendaries per 1,000 clears']);
    }
}
