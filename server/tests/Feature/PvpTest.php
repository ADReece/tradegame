<?php

namespace Tests\Feature;

use App\Events\PlayerAttacked;
use App\Models\AttackLog;
use App\Models\Character;
use App\Models\User;
use App\Services\Game\CharacterService;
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
        $res = $this->actingAsPlayer($a)->postJson('/api/v1/players/Defender/attack')->assertOk()->assertJsonPath('outcome', 'win');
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
        $this->player(['level' => 3], 'Small');
        // Anyone below you can only be counterattacked.
        $this->actingAsPlayer($a)->postJson('/api/v1/players/Small/attack')->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'below your level'));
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
        $res = $this->actingAsPlayer($me)->getJson('/api/v1/players')->assertOk();
        $this->assertSame('Top', $res->json('players.0.name'));
        $this->assertTrue($res->json('players.0.is_me'));
        $this->assertTrue($res->json('players.1.can_attack'));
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
        $this->player(['level' => 9], 'Lower');
        $this->actingAsPlayer($a)->getJson('/api/v1/players/Lower/preview')->assertOk()
            ->assertJsonPath('can_attack', false)->assertJsonPath('reason', 'That player is below your level. You can only counterattack them after they attack you.');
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
        $log = $this->postJson('/api/v1/players/Veteran/attack')->assertOk()->json('log');
        $this->assertContains('info', array_column($log, 'type'));
        $this->assertNull($newbie->fresh()->shield_until); // attackers never get a shield, win or lose
    }

    public function test_bots_do_not_get_a_new_player_shield(): void
    {
        $bot = User::factory()->create(['is_bot' => true]);
        $this->assertNull(app(CharacterService::class)->createFor($bot)->shield_until);
    }

    public function test_defenders_are_notified_and_can_take_revenge_once(): void
    {
        Event::fake([PlayerAttacked::class]);
        $a = $this->player(['atk' => 400, 'def' => 200, 'level' => 10, 'silver' => 0], 'Bully');
        $d = $this->player(['level' => 10, 'silver' => 1000, 'atk' => 100, 'def' => 50], 'Victim');
        $this->actingAsPlayer($a)->postJson('/api/v1/players/Victim/attack')->assertOk()->assertJsonPath('outcome', 'win');

        // A live alert and a system whisper in chat.
        Event::assertDispatched(PlayerAttacked::class, function ($e) use ($d) {
            $p = $e->broadcastWith();

            return $e->log->defender_id === $d->id && $p['outcome'] === 'lost' && $p['revenge_until'] !== null && $p['attacker'] === 'Bully';
        });
        $this->assertDatabaseHas('chat_messages', ['recipient_id' => $d->user_id, 'sender_id' => null]);

        // The victim lost, so they're shielded, but revenge works through shields both ways.
        $this->assertTrue($d->fresh()->isShielded());
        $this->actingAsPlayer($d->fresh())->getJson('/api/v1/revenge')->assertOk()->assertJsonCount(1, 'attacks')->assertJsonPath('attacks.0.attacker', 'Bully');
        $this->getJson('/api/v1/attacks')->assertJsonPath('attacks.0.revenge_until', fn ($v) => $v !== null);
        $p = $this->getJson('/api/v1/players/Bully/preview')->assertOk()->assertJsonPath('revenge.atk_pct', 10);
        $this->assertNotNull($p->json('revenge.until'));
        $this->assertSame($p->json('them.def'), $p->json('them_fighting_def')); // no +20% defending bonus
        $this->assertSame((int) round($p->json('you.atk') * 1.1), $p->json('you_fighting_atk'));

        // A third player sees Bully as a normal defender.
        $other = $this->player(['level' => 10], 'Bystander');
        $q = $this->actingAsPlayer($other)->getJson('/api/v1/players/Bully/preview')->assertJsonPath('revenge', null);
        $this->assertSame((int) round($q->json('them.def') * 1.2), $q->json('them_fighting_def'));
        $this->assertSame($q->json('you.atk'), $q->json('you_fighting_atk'));

        $d->refresh()->update(['hp' => $d->max_hp]); // patched up after the beating
        $res = $this->actingAsPlayer($d->fresh())->postJson('/api/v1/players/Bully/attack');
        $log = $res->assertOk()->json('log');
        $this->assertTrue(collect($log)->contains(fn ($e) => ($e['data']['revenge'] ?? false) === true));
        $this->getJson('/api/v1/revenge')->assertJsonCount(0, 'attacks');
        $this->getJson('/api/v1/players/Bully/preview')->assertJsonPath('revenge', null);
        $this->assertDatabaseHas('attack_logs', ['attacker_id' => $d->id, 'defender_id' => $a->id, 'revenge_of_id' => AttackLog::where('attacker_id', $a->id)->value('id')]);
    }

    public function test_revenge_expires_and_bots_get_a_longer_window(): void
    {
        Event::fake([PlayerAttacked::class]);
        $a = $this->player(['atk' => 400, 'def' => 200, 'level' => 10], 'Raider');
        $this->player(['level' => 10, 'atk' => 50, 'def' => 50], 'Target');
        $this->actingAsPlayer($a)->postJson('/api/v1/players/Target/attack')->assertOk();
        $this->travel(11)->minutes();
        $target = User::where('name', 'Target')->first()->character;
        $this->actingAsPlayer($target)->getJson('/api/v1/revenge')->assertJsonCount(0, 'attacks');
        $this->getJson('/api/v1/players/Raider/preview')->assertJsonPath('revenge', null);

        $botUser = User::factory()->create(['is_bot' => true, 'name' => 'BotDummy']);
        $bot = app(CharacterService::class)->createFor($botUser);
        $bot->forceFill(['level' => 10, 'atk' => 10, 'def' => 10])->save();
        Event::fake([PlayerAttacked::class]);
        $this->actingAsPlayer($a->fresh())->postJson('/api/v1/players/BotDummy/attack')->assertOk();
        Event::assertNotDispatched(PlayerAttacked::class);
        // Bots only act every so often, so they get an hour to strike back (and no alert is sent).
        $until = AttackLog::where('defender_id', $bot->id)->value('revenge_until');
        $this->assertNotNull($until);
        $this->assertEqualsWithDelta(now()->addMinutes(60)->timestamp, \Illuminate\Support\Carbon::parse($until)->timestamp, 5);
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

    public function test_you_can_attack_any_higher_level_and_they_can_only_counterattack(): void
    {
        $small = $this->player(['level' => 5, 'atk' => 300, 'def' => 300, 'max_hp' => 2000, 'hp' => 2000], 'Small');
        $giant = $this->player(['level' => 40], 'Giant');
        $this->actingAsPlayer($giant)->getJson('/api/v1/players/Small/preview')->assertJsonPath('can_attack', false);

        $this->actingAsPlayer($small)->postJson('/api/v1/players/Giant/attack')->assertOk();
        Character::whereKey($giant->id)->update(['hp' => 100]); // patched up after the fight
        // Now the giant can strike back, once, as a counterattack.
        $this->actingAsPlayer($giant->fresh())->getJson('/api/v1/players/Small/preview')->assertJsonPath('can_attack', true);
        $this->postJson('/api/v1/players/Small/attack')->assertOk();
        $this->getJson('/api/v1/players/Small/preview')->assertJsonPath('can_attack', false);
    }
}
