<?php

namespace Tests\Feature;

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
        $this->player(['level' => 20], 'Big');
        $this->actingAsPlayer($a)->postJson('/api/v1/players/Big/attack')->assertUnprocessable()->assertJsonPath('message', 'That player is too far above your level.');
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
        $this->player(['level' => 30], 'Giant');
        $this->actingAsPlayer($a)->getJson('/api/v1/players/Giant/preview')->assertOk()
            ->assertJsonPath('can_attack', false)->assertJsonPath('reason', 'That player is too far above your level.');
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
        $newbie = \App\Models\User::where('name', 'Newbie')->first()->character;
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
        $bot = \App\Models\User::factory()->create(['is_bot' => true]);
        $this->assertNull(app(\App\Services\Game\CharacterService::class)->createFor($bot)->shield_until);
    }
}
