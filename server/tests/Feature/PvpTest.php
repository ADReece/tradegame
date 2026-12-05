<?php

namespace Tests\Feature;

use App\Events\AttackIncoming;
use App\Events\AttackSettled;
use App\Events\PlayerAttacked;
use App\Models\AttackLog;
use App\Models\Character;
use App\Models\User;
use App\Services\Game\CharacterService;
use App\Services\Game\PvpService;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PvpTest extends TestCase
{
    public function test_a_win_takes_silver_and_rating_and_shields_the_loser(): void
    {
        $a = $this->player(['atk' => 400, 'def' => 200, 'level' => 10, 'silver' => 0], 'Attacker');
        $d = $this->player(['level' => 10, 'silver' => 1000], 'Defender');
        $res = $this->actingAsPlayer($a)->attackSettled('Defender')->assertJsonPath('outcome', 'win');
        $this->assertSame(150, $res->json('silver'));
        $this->assertSame(850, (int) $d->fresh()->silver);
        $this->assertSame(500 + $res->json('rating_change'), $a->fresh()->rating);
        $this->assertTrue($d->fresh()->isShielded());
        $this->assertSame(70, $res->json('character.energy'));
        $this->postJson('/api/v1/players/Defender/attack')->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'shielded'));
        $this->getJson('/api/v1/attacks')->assertOk()->assertJsonPath('attacks.0.outcome', 'won');
    }

    public function test_attack_rules(): void
    {
        $a = $this->player(['level' => 10], 'Me');
        $this->player(['level' => 4], 'Small');
        $this->player(['level' => 16], 'Big');
        $this->player(['level' => 5], 'Edge');
        // Only players within 5 levels either way.
        $this->actingAsPlayer($a)->postJson('/api/v1/players/Small/attack')->assertUnprocessable()->assertJsonPath('message', 'You can only attack players within 5 levels of you (level 5–15).');
        $this->postJson('/api/v1/players/Big/attack')->assertUnprocessable();
        $this->getJson('/api/v1/players/Edge/preview')->assertJsonPath('can_attack', true);
        $this->postJson('/api/v1/players/Me/attack')->assertUnprocessable()->assertJsonPath('message', 'You cannot attack yourself.');
        $this->postJson('/api/v1/players/Nobody/attack')->assertNotFound();
        $a->update(['energy' => 10]);
        $this->player(['level' => 10], 'Peer');
        $this->postJson('/api/v1/players/Peer/attack')->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'energy'));
    }

    public function test_rankings_list_players_with_attackability(): void
    {
        $me = $this->player(['rating' => 600], 'Top');
        $this->player([], 'Other');
        $res = $this->actingAsPlayer($me)->getJson('/api/v1/players')->assertOk()->assertJsonPath('energy_cost', config('game.energy.pvp'));
        $this->assertSame('Top', $res->json('players.0.name'));
        $this->assertTrue($res->json('players.0.is_me'));
        $this->assertTrue($res->json('players.1.can_attack'));
    }

    public function test_rankings_sort_by_level_and_open_on_your_page(): void
    {
        $me = $this->player(['level' => 20, 'rating' => 500], 'Me');
        foreach (range(1, 30) as $i) {
            $this->player(['level' => 20 + $i, 'rating' => 1000 + $i], "Above{$i}");
        }
        $this->player(['level' => 20, 'rating' => 400], 'Peer');
        $this->player(['level' => 3, 'rating' => 2000], 'Tiny');

        $res = $this->actingAsPlayer($me)->getJson('/api/v1/players?sort=level&per_page=10&page=me')->assertOk()
            ->assertJsonPath('meta.sort', 'level')->assertJsonPath('meta.my_rank', 31)->assertJsonPath('meta.my_page', 4)
            ->assertJsonPath('meta.current_page', 4)->assertJsonPath('meta.last_page', 4)
            ->assertJsonPath('meta.level_range', ['min' => 15, 'max' => 25]);
        $this->assertSame(['Me', 'Peer', 'Tiny'], array_column($res->json('players'), 'name'));
        $this->assertSame([31, 32, 33], array_column($res->json('players'), 'rank'));
        $this->assertSame([false, true, false], array_column($res->json('players'), 'can_attack'));

        // Page 1 by level starts at the top; by rating, Tiny leads.
        $this->getJson('/api/v1/players?sort=level&per_page=10')->assertJsonPath('players.0.name', 'Above30');
        $this->getJson('/api/v1/players?per_page=10')->assertJsonPath('players.0.name', 'Tiny')->assertJsonPath('meta.sort', 'rating');

        // Only those within level range.
        $inRange = $this->getJson('/api/v1/players?sort=level&in_range=1&page=me')->assertOk()->assertJsonPath('meta.total', 7);
        $this->assertSame('Above5', $inRange->json('players.0.name'));
        $this->getJson('/api/v1/players?sort=name')->assertUnprocessable();
        $this->getJson('/api/v1/players?page=0')->assertUnprocessable();
    }

    public function test_preview_compares_fighters_and_changes_nothing(): void
    {
        $a = $this->player(['atk' => 400, 'def' => 200, 'level' => 10, 'silver' => 100], 'Attacker');
        $d = $this->player(['level' => 10, 'silver' => 1000], 'Defender');
        $res = $this->actingAsPlayer($a)->getJson('/api/v1/players/Defender/preview')->assertOk()
            ->assertJsonPath('you.name', 'Attacker')->assertJsonPath('them.name', 'Defender')
            ->assertJsonPath('them.gear.weapon.key', 'bronze_sword')
            ->assertJsonPath('can_attack', true)->assertJsonPath('energy_cost', 30)
            ->assertJsonPath('stakes.win.silver', 150)->assertJsonPath('stakes.loss.silver', -15);
        $this->assertEqualsWithDelta(100, $res->json('odds.win') + $res->json('odds.loss') + $res->json('odds.draw'), 2, 'odds are rounded percentages');
        $this->assertGreaterThanOrEqual(95, $res->json('odds.win'), 'a much stronger attacker should almost always win');
        $this->assertGreaterThan($res->json('them.def'), $res->json('them_fighting_def'));
        $this->assertGreaterThan(0, $res->json('stakes.win.rating'));
        // Nothing happened: no energy spent, no fight logged, no silver moved.
        $this->assertSame(100, $a->fresh()->energy);
        $this->assertSame(1000, (int) $d->fresh()->silver);
        $this->assertDatabaseCount('attack_logs', 0);
    }

    public function test_preview_explains_why_you_cannot_attack(): void
    {
        $a = $this->player(['level' => 10], 'Me');
        $this->player(['level' => 4], 'Lower');
        $this->actingAsPlayer($a)->getJson('/api/v1/players/Lower/preview')->assertOk()
            ->assertJsonPath('can_attack', false)->assertJsonPath('reason', 'You can only attack players within 5 levels of you (level 5–15).');
        $this->getJson('/api/v1/players/Nobody/preview')->assertNotFound();
    }

    public function test_evenly_matched_low_level_fights_rarely_draw_and_preview_shows_chances(): void
    {
        // The old 15-round limit drew most of these: ~120 HP against ~6 damage a hit.
        $a = $this->player(['level' => 3, 'atk' => 5, 'def' => 5, 'max_hp' => 120, 'hp' => 120], 'Lowa');
        $this->player(['level' => 3, 'atk' => 5, 'def' => 5, 'max_hp' => 120, 'hp' => 120], 'Lowb');
        $p = $this->actingAsPlayer($a)->getJson('/api/v1/players/Lowb/preview')->assertOk()
            ->assertJsonStructure(['combat' => ['you' => ['hit', 'dodge', 'parry', 'block'], 'them' => ['hit', 'dodge', 'parry', 'block']]]);
        $this->assertLessThanOrEqual(5, $p->json('odds.draw'));
        $this->assertSame(88, $p->json('combat.you.hit'));
        $this->assertSame($p->json('combat.you.hit'), $p->json('combat.them.hit'));

        // A well-armoured defender avoids more of your swings than you do of theirs.
        $this->player(['level' => 3, 'atk' => 5, 'def' => 40, 'max_hp' => 120, 'hp' => 120], 'Lowtank');
        $t = $this->getJson('/api/v1/players/Lowtank/preview')->json('combat');
        foreach (['dodge', 'parry', 'block'] as $k) {
            $this->assertGreaterThan($t['you'][$k], $t['them'][$k], $k);
        }
    }

    public function test_new_players_start_shielded_and_attacking_drops_your_shield(): void
    {
        $res = $this->postJson('/api/v1/auth/register', ['name' => 'Newbie', 'email' => 'newbie@example.test', 'password' => 'secret-pass-1', 'device_name' => 'cli'])->assertCreated();
        $newbie = User::where('name', 'Newbie')->first()->character;
        $this->assertTrue($newbie->isShielded());
        $this->assertEqualsWithDelta(48 * 3600, now()->diffInSeconds($newbie->shield_until), 60);

        // Nobody can attack them...
        $vet = $this->player(['level' => 1], 'Veteran');
        $this->actingAsPlayer($vet)->postJson('/api/v1/players/Newbie/attack')->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'shielded'));

        // ...until they attack someone themselves.
        $this->actingAsPlayer($newbie)->getJson('/api/v1/players/Veteran/preview')->assertOk()->assertJsonPath('your_shield_until', fn ($v) => $v !== null);
        $log = $this->attackSettled('Veteran')->json('log');
        $this->assertContains('info', array_column($log, 'type'));
        $this->assertNull($newbie->fresh()->shield_until); // attackers never get a shield, win or lose
    }

    public function test_bots_do_not_get_a_new_player_shield(): void
    {
        $bot = User::factory()->create(['is_bot' => true]);
        $this->assertNull(app(CharacterService::class)->createFor($bot)->shield_until);
    }

    public function test_the_victim_gets_ten_seconds_to_counter_and_then_the_fight_is_theirs(): void
    {
        Event::fake([PlayerAttacked::class, AttackIncoming::class, AttackSettled::class]);
        $a = $this->player(['atk' => 20, 'def' => 10, 'level' => 10, 'silver' => 1000], 'Bully');
        $d = $this->player(['atk' => 400, 'def' => 200, 'level' => 10, 'silver' => 0], 'Victim');
        $this->player(['level' => 10], 'Bystander');

        $this->actingAsPlayer($a)->getJson('/api/v1/players/Victim/preview')->assertJsonPath('counter.seconds', 10)->assertJsonPath('counter.atk_pct', 10);
        $id = $this->postJson('/api/v1/players/Victim/attack')->assertOk()
            ->assertJsonPath('pending.defender', 'Victim')->assertJsonPath('pending.seconds', 10)->assertJsonPath('character.energy', 70)->json('pending.id');
        Event::assertDispatched(AttackIncoming::class, fn ($e) => $e->broadcastWith()['attacker'] === 'Bully');
        $this->assertDatabaseCount('attack_logs', 0);
        // While it's waiting, nobody else can get into it, and asking early just says it's still waiting.
        $this->postJson('/api/v1/players/Bystander/attack')->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'already in a fight'));
        $this->postJson("/api/v1/attacks/$id/resolve")->assertOk()->assertJsonPath('pending.id', $id);

        $this->travel(4)->seconds();
        $this->actingAsPlayer($d->fresh())->getJson('/api/v1/attacks/incoming')->assertJsonCount(1, 'attacks')->assertJsonPath('attacks.0.attacker', 'Bully');
        $res = $this->postJson("/api/v1/attacks/$id/counter")->assertOk()
            ->assertJsonPath('outcome', 'win')->assertJsonPath('countered', true)->assertJsonPath('defender.name', 'Bully');
        $this->assertSame(150, $res->json('silver'));
        $this->assertTrue((bool) ($res->json('log.0.data.counter')));
        $this->assertSame(150, (int) $d->fresh()->silver);
        $this->assertTrue($a->fresh()->isShielded(), 'the beaten attacker gets the usual shield');
        // One fight, logged as Bully's attack that Victim countered.
        $this->assertDatabaseCount('attack_logs', 1);
        $this->assertDatabaseHas('attack_logs', ['attacker_id' => $a->id, 'defender_id' => $d->id, 'winner_id' => $d->id, 'countered' => true]);
        $this->postJson("/api/v1/attacks/$id/counter")->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'Too late'));
        Event::assertDispatched(PlayerAttacked::class, fn ($e) => $e->broadcastWith()['countered'] === true && $e->broadcastWith()['outcome'] === 'won' && $e->broadcastWith()['pending_id'] === $id);
        Event::assertDispatched(AttackSettled::class);
        $this->assertDatabaseHas('chat_messages', ['recipient_id' => $d->user_id, 'sender_id' => null]);

        // The attacker's screen asks how it went: countered and beaten.
        $this->actingAsPlayer($a->fresh())->postJson("/api/v1/attacks/$id/resolve")->assertOk()
            ->assertJsonPath('outcome', 'loss')->assertJsonPath('countered', true)->assertJsonPath('silver', -150)->assertJsonPath('defender.name', 'Victim');
        $this->getJson('/api/v1/attacks')->assertJsonPath('attacks.0.outcome', 'lost')->assertJsonPath('attacks.0.countered', true);
    }

    public function test_without_a_counter_the_attack_is_settled_when_the_window_closes(): void
    {
        Event::fake([PlayerAttacked::class, AttackIncoming::class, AttackSettled::class]);
        $a = $this->player(['atk' => 400, 'def' => 200, 'level' => 10, 'silver' => 0], 'Raider');
        $d = $this->player(['level' => 10, 'silver' => 1000], 'Target');
        $id = $this->actingAsPlayer($a)->postJson('/api/v1/players/Target/attack')->json('pending.id');
        $this->travel(13)->seconds();
        // Too late to counter: the fight goes ahead as a normal attack.
        $this->actingAsPlayer($d->fresh())->postJson("/api/v1/attacks/$id/counter")->assertUnprocessable();
        $this->assertDatabaseHas('attack_logs', ['attacker_id' => $a->id, 'winner_id' => $a->id, 'countered' => false]);
        $this->actingAsPlayer($a->fresh())->postJson("/api/v1/attacks/$id/resolve")->assertOk()->assertJsonPath('outcome', 'win')->assertJsonPath('countered', false)->assertJsonPath('silver', 150);
        Event::assertDispatched(PlayerAttacked::class, fn ($e) => $e->broadcastWith()['outcome'] === 'lost' && ! $e->broadcastWith()['countered']);

        // Nobody asking? The scheduler settles it.
        $this->player(['level' => 10, 'silver' => 1000], 'Other');
        $this->travel(2)->hours(); // past the target's shield and back to full energy
        $a->refresh()->forceFill(['energy' => 100])->save();
        $this->actingAsPlayer($a)->postJson('/api/v1/players/Other/attack')->assertJsonPath('pending.defender', 'Other');
        $this->travel(11)->seconds();
        $this->assertSame(1, app(PvpService::class)->resolveDue());
        $this->assertDatabaseCount('attack_logs', 2);
        $this->assertSame(0, app(PvpService::class)->resolveDue());
    }

    public function test_only_the_bot_token_may_listen_for_discord_alerts(): void
    {
        // The null broadcaster used in tests lets everyone in; check with Reverb's rules.
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'k', 'broadcasting.connections.reverb.secret' => 's', 'broadcasting.connections.reverb.app_id' => '1']);
        app(BroadcastManager::class)->forgetDrivers();
        require base_path('routes/channels.php');
        $p = $this->player([], 'Plain');
        $this->actingAsPlayer($p)->postJson('/api/broadcasting/auth', ['socket_id' => '1.1', 'channel_name' => 'private-discord.alerts'])->assertForbidden();
        Sanctum::actingAs($p->user, ['discord:act']);
        $this->postJson('/api/broadcasting/auth', ['socket_id' => '1.1', 'channel_name' => 'private-discord.alerts'])->assertOk();
    }

    public function test_higher_level_victims_and_bots_cannot_wait_so_those_fights_are_instant(): void
    {
        Event::fake([PlayerAttacked::class, AttackIncoming::class, AttackSettled::class]);
        $small = $this->player(['level' => 5, 'atk' => 300, 'def' => 300, 'max_hp' => 2000, 'hp' => 2000], 'Small');
        $this->player(['level' => 10], 'Giant');
        // The giant is above the attacker, so there's no counter and no wait.
        $this->actingAsPlayer($small)->getJson('/api/v1/players/Giant/preview')->assertJsonPath('counter', null);
        $this->postJson('/api/v1/players/Giant/attack')->assertOk()->assertJsonPath('pending', null)->assertJsonPath('countered', false)->assertJsonPath('outcome', fn ($o) => in_array($o, ['win', 'loss', 'draw'], true));
        Event::assertNotDispatched(AttackIncoming::class);

        // Bots decide on the spot whether to counter.
        $botUser = User::factory()->create(['is_bot' => true, 'name' => 'BotDummy']);
        app(CharacterService::class)->createFor($botUser)->forceFill(['level' => 5, 'atk' => 10, 'def' => 10])->save();
        $this->travel(2)->hours();
        $small->refresh()->forceFill(['energy' => 100, 'hp' => 2000])->save();
        config(['game.bots.counter_pct' => 100]);
        $this->actingAsPlayer($small->fresh())->postJson('/api/v1/players/BotDummy/attack')->assertOk()->assertJsonPath('countered', true);
        Event::assertDispatchedTimes(PlayerAttacked::class, 1); // the giant was told; bots aren't
    }

    /** Attacks, and if the defender gets a counter window, lets it run out and asks for the result. */
    private function attackSettled(string $name): \Illuminate\Testing\TestResponse
    {
        $r = $this->postJson("/api/v1/players/$name/attack")->assertOk();
        if (! $id = $r->json('pending.id')) {
            return $r;
        }
        $this->travel(11)->seconds();

        return $this->postJson("/api/v1/attacks/$id/resolve")->assertOk();
    }
}
