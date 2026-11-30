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
}
