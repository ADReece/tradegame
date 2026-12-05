<?php

namespace Tests\Feature;

use App\Events\PlayerNotice;
use App\Events\RaidAnnounced;
use App\Events\RaidStruck;
use App\Game\Balance;
use App\Models\ChatMessage;
use App\Models\Enemy;
use App\Models\Item;
use App\Models\Raid;
use App\Models\RaidParticipant;
use App\Services\Game\RaidService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class RaidTest extends TestCase
{
    public function test_event_schedule_follows_uk_time_through_clock_changes(): void
    {
        $raids = app(RaidService::class);
        $slots = $raids->slots(CarbonImmutable::parse('2027-03-27 00:00 UTC'), CarbonImmutable::parse('2027-03-28 23:59 UTC'));
        $fmt = array_map(fn ($s) => $s['kind'].' '.$s['start']->format('D H:i').'Z', $slots);
        $this->assertSame(['daily Sat 12:00Z', 'daily Sat 20:00Z', 'weekly Sat 21:00Z', 'daily Sun 11:00Z', 'daily Sun 19:00Z'], $fmt);
    }

    public function test_events_spawn_once_per_tier_with_players_and_announce_in_chat(): void
    {
        $this->player(['level' => 15, 'last_seen_at' => now()]);   // tier 1
        $this->player(['level' => 60, 'last_seen_at' => now()]);   // tier 3
        CarbonImmutable::setTestNow('2026-12-02 12:05 UTC');
        Carbon::setTestNow('2026-12-02 12:05 UTC');
        $raids = app(RaidService::class);
        $raids->tick();
        $raids->tick();
        $this->assertSame([1, 3], Raid::where('kind', 'daily')->orderBy('tier')->pluck('tier')->all(), 'one raid per tier with players');
        $raid = Raid::where('kind', 'daily')->where('tier', 1)->first();
        $this->assertSame('2026-12-02 13:30:00', $raid->ends_at->utc()->format('Y-m-d H:i:s'));
        $this->assertCount(3, $raid->stages, 'tier 1 dailies have three bosses');
        $this->assertCount(6, Raid::where('tier', 3)->first()->stages);
        $this->assertTrue(ChatMessage::whereNull('sender_id')->where('body', 'like', '⚔ Daily raid: Barrowdeep (levels 1–20) has begun: 3 bosses%')->exists());
        Carbon::setTestNow('2026-12-02 13:31 UTC');
        CarbonImmutable::setTestNow('2026-12-02 13:31 UTC');
        $raids->tick();
        $this->assertSame('expired', $raid->fresh()->status);
        $this->assertTrue(ChatMessage::whereNull('sender_id')->where('body', 'like', '%brought down 0 of 3 bosses%')->exists());
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
    }

    public function test_raid_bosses_are_their_own_and_the_weekly_is_the_longest(): void
    {
        $raids = app(RaidService::class);
        foreach (config('game.raids.tiers') as $t => $cfg) {
            $daily = $raids->lineup('daily', $t);
            $weekly = $raids->lineup('weekly', $t);
            $this->assertCount($cfg['bosses'], $daily);
            $this->assertCount($cfg['bosses'] + 2, $weekly);
            $this->assertSame($weekly->sortBy('level')->pluck('id')->all(), $weekly->pluck('id')->all(), 'weakest first');
            $this->assertNotContains($weekly->last()->id, $daily->pluck('id')->all(), "the weekly's final boss is the weekly's alone");
            // Below the Legendary floor the raid's Legendary prize joins its gear, a rarity lower.
            $legendary = $cfg['min'] >= config('game.rarity_min_level.5');
            $this->assertSame($legendary ? 10 : 11, Item::where('raid_tier', $t)->where('source', 'raid')->where('rarity', '<', 5)->count());
            $this->assertSame($legendary ? 1 : 0, Item::where('raid_tier', $t)->where('source', 'raid')->where('rarity', 5)->count());
            $this->assertSame(4, Item::where('raid_tier', $t)->where('source', 'weekly')->count());
            $this->assertSame(Balance::capRarity(5, $cfg['min']), (int) Item::where('raid_tier', $t)->whereIn('source', ['raid', 'weekly'])->max('rarity'));
        }
        // Raid bosses never roam as the world boss.
        for ($i = 0; $i < 5; $i++) {
            $raids->summonWorld(true);
            $this->assertNull(Raid::where('kind', 'world')->where('status', 'active')->first()->enemy->raid_tier);
        }
    }

    /** Knocks the current boss down to 1 HP, then $who finishes it. */
    private function finishBoss(Raid $raid, $who)
    {
        $raid->refresh()->update(['hp' => 1]);
        $who->refresh()->forceFill(['energy' => 100, 'hp' => $who->effectiveMaxHp()])->save();

        return $this->actingAsPlayer($who)->postJson("/api/v1/raids/{$raid->id}/strike")->assertOk();
    }

    public function test_bosses_fall_in_turn_and_a_full_clear_hands_out_raid_gear(): void
    {
        $a = $this->player(['level' => 15, 'atk' => 50, 'last_seen_at' => now()], 'Raider1');
        $b = $this->player(['level' => 15, 'atk' => 50, 'last_seen_at' => now()], 'Raider2');
        $raids = app(RaidService::class);
        $raid = $raids->spawnEvent('daily', CarbonImmutable::now()->subMinute(), CarbonImmutable::now()->addHour(), 1);
        $first = $raid->enemy->name;

        $this->actingAsPlayer($a)->postJson("/api/v1/raids/{$raid->id}/strike")->assertOk()->assertJsonPath('raid.my_hits', 1)->assertJsonPath('raid.stage', 1);
        $silverBefore = (int) $a->fresh()->silver;
        $res = $this->finishBoss($raid, $b);
        $res->assertJsonPath('raid.status', 'active')->assertJsonPath('raid.stage', 2)->assertJsonPath('raid.stages.0.state', 'down')->assertJsonPath('raid.stages.1.state', 'up');
        $this->assertGreaterThan($silverBefore, (int) $a->fresh()->silver, 'each boss pays out as it falls');
        $this->assertNotSame($first, $raid->fresh()->enemy->name);
        $this->assertSame((int) $raid->fresh()->max_hp, (int) $raid->fresh()->hp, 'the next boss starts at full health');
        $this->assertTrue(ChatMessage::whereNull('sender_id')->where('body', 'like', "%{$first} has fallen!%")->exists());

        $this->finishBoss($raid, $a);
        config(['game.raids.legendary_per_mille' => 1000]);
        $this->finishBoss($raid, $b)->assertJsonPath('raid.status', 'slain');

        // Tier 1 is below the Epic floor: its raid gear is Rare, and there is no Legendary prize.
        $this->assertSame(0, Item::where('raid_tier', 1)->where('rarity', '>=', 4)->count());
        $epics = Item::where('raid_tier', 1)->where('source', 'raid')->pluck('id');
        foreach ([$a, $b] as $who) {
            $this->assertSame(1, $epics->sum(fn ($id) => $who->fresh()->quantityOf($id)), 'one piece of raid gear each');
        }
        $top = $raid->participants()->orderByDesc('damage')->first()->character;
        $this->assertSame(1, $top->quantityOf(Item::idByKey('crate_gilded')));
        $this->actingAsPlayer($a)->postJson("/api/v1/raids/{$raid->id}/strike")->assertUnprocessable()->assertJsonPath('message', 'That raid is over.');
        $this->assertTrue(ChatMessage::whereNull('sender_id')->where('body', 'like', '%is cleared: all 3 bosses slain by 2 raiders%')->exists());
        $this->actingAsPlayer($a)->getJson('/api/v1/raids')->assertJsonPath('last_raid.id', $raid->id)->assertJsonPath('last_raid.status', 'slain')
            ->assertJsonPath('last_raid.my_loot', fn ($l) => count($l) > 0)->assertJsonPath('last_world', null);
        $this->assertFalse(ChatMessage::whereNull('sender_id')->where('body', 'like', '🌟 % won %from Barrowdeep!')->exists(), 'no Legendaries at tier 1');
    }

    public function test_a_weekly_clears_rare_upgrade_can_be_weekly_only_gear_but_not_for_passengers_or_bots(): void
    {
        config(['game.raids.weekly_legendary_per_mille' => 1000]);
        $a = $this->player(['level' => 15, 'atk' => 50, 'last_seen_at' => now()], 'Raider1');
        $tiny = $this->player(['level' => 15, 'atk' => 1, 'last_seen_at' => now()], 'Passenger');
        $bot = $this->player(['level' => 15, 'atk' => 50, 'last_seen_at' => now()], 'Botty');
        $bot->user->forceFill(['is_bot' => true])->save();
        $raid = app(RaidService::class)->spawnEvent('weekly', CarbonImmutable::now()->subMinute(), CarbonImmutable::now()->addHours(3), 1);
        $this->assertCount(5, $raid->stages);

        $this->actingAsPlayer($tiny)->postJson("/api/v1/raids/{$raid->id}/strike")->assertOk();
        RaidParticipant::where('raid_id', $raid->id)->where('character_id', $tiny->id)->update(['damage' => 1]);
        $this->actingAsPlayer($bot)->postJson("/api/v1/raids/{$raid->id}/strike")->assertOk();
        for ($i = 0; $i < 5; $i++) {
            $this->finishBoss($raid, $a);
        }
        RaidParticipant::where('raid_id', $raid->id)->where('character_id', $a->id)->update(['damage' => 1_000_000]);
        $this->assertSame('slain', $raid->fresh()->status);

        $weekly = Item::where('raid_tier', 1)->where('source', 'weekly')->pluck('id');
        $raidGear = Item::where('raid_tier', 1)->pluck('id');
        $this->assertSame(1, $weekly->sum(fn ($id) => $a->fresh()->quantityOf($id)), 'the upgrade: a weekly-only prize');
        $epics = Item::where('raid_tier', 1)->where('source', 'raid')->pluck('id');
        $this->assertSame(0, $epics->sum(fn ($id) => $a->fresh()->quantityOf($id)), 'instead of the Epic, not as well');
        $this->assertSame(0, $raidGear->sum(fn ($id) => $tiny->fresh()->quantityOf($id)), 'too little damage for raid gear');
        $this->assertSame(0, $raidGear->sum(fn ($id) => $bot->fresh()->quantityOf($id)), 'bots never get raid gear');
        $this->assertSame(2, $a->fresh()->quantityOf(Item::idByKey('crate_gilded')), 'weekly top damage: two Gilded Caches');
    }

    public function test_players_see_and_strike_only_their_own_tier(): void
    {
        // Outside any scheduled raid slot, so listing raids doesn't spawn one.
        CarbonImmutable::setTestNow('2026-12-02 03:00 UTC');
        Carbon::setTestNow('2026-12-02 03:00 UTC');
        $low = $this->player(['level' => 10, 'last_seen_at' => now()]);
        $high = $this->player(['level' => 30, 'last_seen_at' => now()]);
        $raids = app(RaidService::class);
        $t1 = $raids->spawnEvent('daily', CarbonImmutable::now()->subMinute(), CarbonImmutable::now()->addHour(), 1);
        $t2 = $raids->spawnEvent('daily', CarbonImmutable::now()->subMinute(), CarbonImmutable::now()->addHour(), 2);

        $mine = $this->actingAsPlayer($low)->getJson('/api/v1/raids')->assertOk();
        $this->assertSame([$t1->id], array_column($mine->json('events'), 'id'));
        $mine->assertJsonPath('tier.name', 'Barrowdeep')->assertJsonPath('tier.bosses', ['daily' => 3, 'weekly' => 5])->assertJsonCount(11, 'tier.loot.epics')->assertJsonCount(4, 'tier.loot.weekly');
        $this->assertSame([$t2->id], array_column($this->actingAsPlayer($high)->getJson('/api/v1/raids')->json('events'), 'id'));

        $this->actingAsPlayer($high)->postJson("/api/v1/raids/{$t1->id}/strike")->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'levels 1–20'));
        // Levelling up mid-raid doesn't lock you out of a raid you joined.
        $this->actingAsPlayer($low)->postJson("/api/v1/raids/{$t1->id}/strike")->assertOk();
        $low->refresh()->forceFill(['level' => 25, 'energy' => 100])->save();
        $this->actingAsPlayer($low)->postJson("/api/v1/raids/{$t1->id}/strike")->assertOk();
        $this->assertContains($t1->id, array_column($this->getJson('/api/v1/raids')->json('events'), 'id'));
    }

    public function test_raid_overview_has_world_boss_next_event_and_schedule(): void
    {
        $c = $this->player(['level' => 20]);
        $res = $this->actingAsPlayer($c)->getJson('/api/v1/raids')->assertOk();
        $this->assertNotNull($res->json('world.boss.name'));
        $this->assertNotNull($res->json('next.starts_at'));
        $this->assertSame('Europe/London', $res->json('schedule.timezone'));
        $c->update(['energy' => 0]);
        $this->postJson('/api/v1/raids/'.$res->json('world.id').'/strike')->assertUnprocessable();
    }

    public function test_world_boss_respawns_within_a_minute_of_its_cooldown_ending(): void
    {
        $raids = app(RaidService::class);
        $first = $raids->world();
        $first->update(['status' => 'slain', 'hp' => 0, 'ended_at' => now()]);

        $this->travel(59)->minutes();
        $raids->tick();
        $this->assertSame(0, Raid::where('kind', 'world')->where('status', 'active')->count());

        // Not waiting for the next hour: the minute tick brings it back.
        $this->travel(2)->minutes();
        $raids->tick();
        $raids->tick();
        $this->assertSame(1, Raid::where('kind', 'world')->where('status', 'active')->count());
        $this->assertTrue(ChatMessage::whereNull('sender_id')->whereNull('recipient_id')->where('body', 'like', '%world boss has appeared%')->exists());
    }

    public function test_spawns_kills_and_escapes_are_announced_publicly_with_the_loot(): void
    {
        Event::fake([RaidAnnounced::class]);
        $a = $this->player(['level' => 15, 'atk' => 50, 'last_seen_at' => now()], 'Raider1');
        $b = $this->player(['level' => 15, 'atk' => 50, 'last_seen_at' => now()], 'Raider2');
        $raids = app(RaidService::class);
        $raid = $raids->spawnEvent('daily', CarbonImmutable::now()->subMinute(), CarbonImmutable::now()->addHour(), 1);
        Event::assertDispatched(RaidAnnounced::class, fn ($e) => $e->type === 'spawned' && $e->raid['id'] === $raid->id
            && $e->raid['hp'] === (int) $raid->max_hp && $e->raid['boss']['name'] === $raid->enemy->name && ! array_key_exists('my_hits', $e->raid)
            && $e->raid['stage_count'] === 3 && $e->raid['title'] === 'Daily raid: Barrowdeep (levels 1–20)'
            && $e->broadcastAs() === 'raid.spawned' && $e->broadcastOn()[0]->name === 'raids');

        $this->actingAsPlayer($a)->postJson("/api/v1/raids/{$raid->id}/strike")->assertOk();
        $this->finishBoss($raid, $b);
        $this->finishBoss($raid, $b);
        $this->finishBoss($raid, $b);
        Event::assertDispatched(RaidAnnounced::class, function ($e) {
            if ($e->type !== 'slain') {
                return false;
            }
            $this->assertSame('slain', $e->raid['status']);
            $this->assertCount(2, $e->loot);
            $this->assertSame([1, 2], array_column($e->loot, 'rank'));
            $this->assertEqualsCanonicalizing(['Raider1', 'Raider2'], array_column($e->loot, 'name'));
            $top = $e->loot[0];
            $this->assertGreaterThan(0, $top['silver']);
            $this->assertGreaterThan(0, $top['xp']);
            $this->assertContains(Item::byKey('crate_gilded')->name, array_column($top['items'], 'name'));
            $this->assertContains(['name' => Item::byKey('key_cache')->name, 'quantity' => 2], $top['items']);

            return true;
        });

        $world = $raids->world();
        Event::assertDispatched(RaidAnnounced::class, fn ($e) => $e->type === 'spawned' && $e->raid['kind'] === 'world' && $e->raid['id'] === $world->id);
        $world->update(['ends_at' => now()->subMinute()]);
        $raids->world();
        Event::assertDispatched(RaidAnnounced::class, fn ($e) => $e->type === 'escaped' && $e->raid['id'] === $world->id && $e->raid['status'] === 'expired');
    }

    /** A world boss of exactly $level, live now. */
    private function worldBoss(int $level): Raid
    {
        $boss = Enemy::where('is_boss', true)->whereNull('raid_tier')->where('level', $level)->firstOrFail();

        return Raid::create(['status' => 'active', 'kind' => 'world', 'enemy_id' => $boss->id, 'max_hp' => 100_000, 'hp' => 100_000, 'starts_at' => now(), 'ends_at' => now()->addDays(3)]);
    }

    public function test_the_world_boss_suits_the_players_around(): void
    {
        $this->player(['level' => 80, 'last_seen_at' => now()]);
        $this->assertSame(75, app(RaidService::class)->world()->enemy->level, 'the strongest boss at or just above them');
        $this->assertTrue(ChatMessage::whereNull('sender_id')->where('body', 'like', '%(Lv 75), for heroes up to level 90.%')->exists());
    }

    public function test_much_stronger_players_leave_a_world_boss_to_those_it_suits(): void
    {
        $raid = $this->worldBoss(15);
        $over = $this->player(['level' => 31, 'last_seen_at' => now()]);
        $fits = $this->player(['level' => 30, 'last_seen_at' => now()]);

        $this->actingAsPlayer($over)->getJson('/api/v1/raids')->assertJsonPath('world.max_level', 30);
        $this->actingAsPlayer($over)->postJson("/api/v1/raids/{$raid->id}/strike")->assertUnprocessable()
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'up to level 30'));
        $this->actingAsPlayer($fits)->postJson("/api/v1/raids/{$raid->id}/strike")->assertOk();
        // Outlevelling it mid-fight doesn't lock you out.
        $fits->refresh()->forceFill(['level' => 40, 'energy' => 100])->save();
        $this->actingAsPlayer($fits)->postJson("/api/v1/raids/{$raid->id}/strike")->assertOk();
    }

    public function test_world_boss_loot_is_gear_from_around_its_level(): void
    {
        config(['game.raids.world.gear_upgrade_pct' => 0]);
        $raid = $this->worldBoss(15);
        $top = $this->player(['level' => 15, 'atk' => 50, 'last_seen_at' => now()], 'Top');
        $bot = $this->player(['level' => 15, 'last_seen_at' => now()], 'Bot');
        $bot->user->forceFill(['is_bot' => true])->save();
        $this->actingAsPlayer($bot)->postJson("/api/v1/raids/{$raid->id}/strike")->assertOk();
        $raid->refresh()->update(['hp' => 1]);
        $top->refresh()->forceFill(['energy' => 100])->save();
        $res = $this->actingAsPlayer($top)->postJson("/api/v1/raids/{$raid->id}/strike")->assertOk();
        $this->assertSame('slain', $raid->fresh()->status);

        $gear = fn ($c) => Item::whereIn('id', $c->fresh()->inventory()->pluck('item_id'))->where('source', 'drop')->get();
        $mine = $gear($top);
        $this->assertCount(1, $mine);
        // The final blow's log lists what it won, with the items to show them.
        $looted = array_column(array_filter($res->json('log'), fn ($e) => $e['type'] === 'loot'), 'data');
        $this->assertContains($mine->first()->id, array_column($looted, 'item_id'));
        $this->assertContains($mine->first()->id, array_column($res->json('log_items'), 'id'));
        $this->assertSame(3, (int) $mine->first()->rarity, 'top damage: an Epic, but none exist at level 15 so a Rare');
        $this->assertTrue($mine->first()->level_req >= 3 && $mine->first()->level_req <= 23, 'from near the boss\'s level');
        $this->assertLessThanOrEqual(3, (int) $gear($bot)->first()?->rarity);
        $this->assertTrue($top->fresh()->inventory()->where('item_id', Item::idByKey('crate_warlord'))->exists(), 'a low boss gives low-tier crates');
        $this->assertFalse($top->fresh()->inventory()->where('item_id', Item::idByKey('crate_gilded'))->exists());
    }

    public function test_every_world_boss_raider_sees_how_it_fell_and_what_they_got(): void
    {
        Event::fake([PlayerNotice::class]);
        $raid = $this->worldBoss(15);
        $a = $this->player(['level' => 15, 'atk' => 50, 'last_seen_at' => now()], 'Helper');
        $b = $this->player(['level' => 15, 'atk' => 50, 'last_seen_at' => now()], 'Finisher');
        $this->actingAsPlayer($a)->postJson("/api/v1/raids/{$raid->id}/strike")->assertOk();
        $silver = (int) $a->fresh()->silver;
        $this->finishBoss($raid, $b);

        // The helper, who wasn't striking when it fell, hears about it live and in their notices.
        Event::assertDispatched(PlayerNotice::class, fn ($e) => $e->user->is($a->user) && $e->type === 'raid.won'
            && $e->data['raid_id'] === $raid->id && $e->data['by'] === 'Finisher' && $e->data['silver'] === (int) $a->fresh()->silver - $silver
            && count($e->data['items']) > 0 && $e->data['kind'] === 'world');
        Event::assertNotDispatched(PlayerNotice::class, fn ($e) => $e->user->is($b->user) && $e->type === 'raid.won');
        $this->assertTrue(ChatMessage::where('recipient_id', $a->user->id)->where('body', 'like', "🏆 % has been slain by Finisher's blow! You placed #%")->exists());

        // And the Hunt page keeps their results after the boss is gone.
        $res = $this->actingAsPlayer($a)->getJson('/api/v1/raids')->assertOk()->assertJsonPath('world', null)
            ->assertJsonPath('last_world.id', $raid->id)->assertJsonPath('last_world.status', 'slain')
            ->assertJsonPath('last_world.my_silver', (int) $a->fresh()->silver - $silver);
        $loot = $res->json('last_world.my_loot');
        $this->assertNotEmpty($loot);
        foreach ($loot as $l) {
            $this->assertGreaterThanOrEqual($l['quantity'], $a->fresh()->quantityOf($l['item']['id']));
        }
        $this->assertContains($res->json('last_world.my_rank'), [1, 2]);
        $this->actingAsPlayer($b)->getJson('/api/v1/raids')->assertJsonPath('last_world.id', $raid->id)->assertJsonPath('last_world.my_loot', fn ($l) => count($l) > 0);
    }

    public function test_every_strike_lands_in_the_live_log_everyone_sees(): void
    {
        Event::fake([RaidStruck::class]);
        $a = $this->player(['level' => 10, 'energy' => 100, 'last_seen_at' => now()], 'Ann');
        $b = $this->player(['level' => 10, 'energy' => 100, 'last_seen_at' => now()], 'Bo');
        $boss = app(RaidService::class)->world();
        $this->actingAsPlayer($a)->postJson("/api/v1/raids/{$boss->id}/strike")->assertOk();
        $this->actingAsPlayer($b)->postJson("/api/v1/raids/{$boss->id}/strike")->assertOk();
        Event::assertDispatchedTimes(RaidStruck::class, 2);

        $feed = $this->actingAsPlayer($a)->getJson('/api/v1/raids')->assertOk()->json('world.feed');
        $this->assertSame(['Bo', 'Ann'], array_column($feed, 'name'), 'newest first, everyone\'s strikes');
        $this->assertSame($boss->enemy->name, $feed[0]['boss']);
        $this->assertGreaterThan(0, $feed[0]['damage']);
    }

    public function test_world_boss_never_guarantees_better_than_epic(): void
    {
        $level = (int) Enemy::where('is_boss', true)->whereNull('raid_tier')->where('level', '>=', 65)->min('level');
        foreach ([0 => 4, 1000 => 5] as $perMille => $rarity) {
            config(['game.raids.world.gear_upgrade_pct' => 100, 'game.raids.legendary_per_mille' => $perMille]);
            Raid::query()->update(['status' => 'slain', 'ended_at' => now()]);
            $raid = $this->worldBoss($level);
            $top = $this->player(['level' => $level, 'atk' => 500, 'energy' => 100, 'last_seen_at' => now()], "Top{$perMille}");
            $raid->update(['hp' => 1]);
            $this->actingAsPlayer($top)->postJson("/api/v1/raids/{$raid->id}/strike")->assertOk();
            $this->assertSame('slain', $raid->fresh()->status);
            $mine = Item::whereIn('id', $top->fresh()->inventory()->pluck('item_id'))->where('source', 'drop')->get();
            $this->assertSame([$rarity], $mine->pluck('rarity')->map(fn ($r) => (int) $r)->all(), $perMille ? 'the Epic became a Legendary' : 'an upgraded Epic stays Epic');
        }
    }
}
