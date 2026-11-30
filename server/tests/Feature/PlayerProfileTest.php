<?php

namespace Tests\Feature;

use App\Models\AttackLog;
use App\Models\Item;
use Tests\TestCase;

class PlayerProfileTest extends TestCase
{
    public function test_a_players_profile_shows_stats_gear_rank_and_record(): void
    {
        $me = $this->player(['level' => 5, 'rating' => 1000], 'Viewer');
        $them = $this->player(['level' => 6, 'rating' => 1200, 'atk' => 20], 'Target');
        $sword = Item::where('slot', 1)->where('level_req', '<=', 6)->first();
        app(\App\Services\Game\InventoryService::class)->give($them, $sword->id);
        app(\App\Services\Game\InventoryService::class)->equip($them, $sword);
        AttackLog::create(['attacker_id' => $them->id, 'defender_id' => $me->id, 'winner_id' => $them->id, 'attacker_damage_taken' => 1, 'defender_damage_taken' => 5, 'silver' => 10, 'rating_change' => 12]);
        AttackLog::create(['attacker_id' => $me->id, 'defender_id' => $them->id, 'winner_id' => null, 'attacker_damage_taken' => 1, 'defender_damage_taken' => 1, 'silver' => 0, 'rating_change' => 0]);

        $p = $this->actingAsPlayer($me)->getJson('/api/v1/players/Target')->assertOk()
            ->assertJsonStructure(['player' => ['name', 'level', 'rating', 'rank', 'hp', 'max_hp', 'atk', 'def', 'gear' => ['weapon', 'shield', 'armour', 'pet', 'trinket'], 'effect_lines', 'pvp' => ['wins', 'losses', 'draws'], 'joined_at', 'last_seen_at', 'can_attack', 'reason', 'is_me', 'is_bot']])
            ->json('player');
        $this->assertSame('Target', $p['name']);
        $this->assertSame($sword->id, $p['gear']['weapon']['id']);
        $this->assertSame(['wins' => 1, 'losses' => 0, 'draws' => 1], $p['pvp']);
        $this->assertLessThan($this->getJson('/api/v1/players/Viewer')->json('player.rank'), $p['rank']);
        $this->assertFalse($p['is_me']);
    }

    public function test_your_own_profile_cannot_be_attacked_and_unknown_players_404(): void
    {
        $me = $this->player([], 'Solo');
        $p = $this->actingAsPlayer($me)->getJson('/api/v1/players/Solo')->assertOk()->json('player');
        $this->assertTrue($p['is_me']);
        $this->assertFalse($p['can_attack']);
        $this->getJson('/api/v1/players/Nobody')->assertNotFound();
    }
}
