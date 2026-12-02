<?php

namespace Tests\Feature;

use App\Events\RaidAnnounced;
use App\Models\ChatMessage;
use App\Models\Item;
use App\Models\Raid;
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

    public function test_events_spawn_once_during_their_slot_and_announce_in_chat(): void
    {
        $this->player(['level' => 15, 'last_seen_at' => now()]);
        CarbonImmutable::setTestNow('2026-12-02 12:05 UTC');
        Carbon::setTestNow('2026-12-02 12:05 UTC');
        $raids = app(RaidService::class);
        $raids->tick();
        $raids->tick();
        $this->assertSame(1, Raid::where('kind', 'daily')->count());
        $raid = Raid::where('kind', 'daily')->first();
        $this->assertSame('2026-12-02 13:00:00', $raid->ends_at->utc()->format('Y-m-d H:i:s'));
        $this->assertDatabaseHas('chat_messages', ['sender_id' => null]);
        Carbon::setTestNow('2026-12-02 13:01 UTC');
        CarbonImmutable::setTestNow('2026-12-02 13:01 UTC');
        $raids->tick();
        $this->assertSame('expired', $raid->fresh()->status);
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
    }

    public function test_striking_and_killing_a_boss_pays_everyone(): void
    {
        $a = $this->player(['level' => 15, 'atk' => 50, 'last_seen_at' => now()], 'Raider1');
        $b = $this->player(['level' => 15, 'atk' => 50, 'last_seen_at' => now()], 'Raider2');
        $raids = app(RaidService::class);
        $raid = $raids->spawnEvent('daily', CarbonImmutable::now()->subMinute(), CarbonImmutable::now()->addHour());
        $this->assertGreaterThan(0, $raid->max_hp);

        $this->actingAsPlayer($a)->postJson("/api/v1/raids/{$raid->id}/strike")->assertOk()->assertJsonPath('raid.my_hits', 1);
        $raid->update(['hp' => 1]);
        $silverBefore = (int) $a->fresh()->silver;
        $this->actingAsPlayer($b)->postJson("/api/v1/raids/{$raid->id}/strike")->assertOk()->assertJsonPath('raid.status', 'slain');
        $this->assertGreaterThan($silverBefore, (int) $a->fresh()->silver);
        $top = $raid->participants()->orderByDesc('damage')->first()->character;
        $this->assertSame(1, $top->quantityOf(Item::idByKey('crate_gilded')));
        $this->actingAsPlayer($a)->postJson("/api/v1/raids/{$raid->id}/strike")->assertUnprocessable()->assertJsonPath('message', 'That raid is over.');
        $this->assertTrue(ChatMessage::whereNull('sender_id')->where('body', 'like', '%has been slain by 2 raiders%')->exists());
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
        $raid = $raids->spawnEvent('daily', CarbonImmutable::now()->subMinute(), CarbonImmutable::now()->addHour());
        Event::assertDispatched(RaidAnnounced::class, fn ($e) => $e->type === 'spawned' && $e->raid['id'] === $raid->id
            && $e->raid['hp'] === (int) $raid->max_hp && $e->raid['boss']['name'] === $raid->enemy->name && ! array_key_exists('my_hits', $e->raid)
            && $e->broadcastAs() === 'raid.spawned' && $e->broadcastOn()[0]->name === 'raids');

        $this->actingAsPlayer($a)->postJson("/api/v1/raids/{$raid->id}/strike")->assertOk();
        $raid->update(['hp' => 1]);
        $this->actingAsPlayer($b)->postJson("/api/v1/raids/{$raid->id}/strike")->assertOk();
        Event::assertDispatched(RaidAnnounced::class, function ($e) use ($raid) {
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
}
