<?php

namespace Tests\Feature;

use App\Models\Character;
use App\Models\ChatMessage;
use App\Models\Enemy;
use App\Models\Party;
use Tests\TestCase;

class PartyTest extends TestCase
{
    private function join(Character $leader, Character $who): void
    {
        $this->actingAsPlayer($leader)->postJson('/api/v1/party/invite', ['name' => $who->name()])->assertOk();
        $id = $this->actingAsPlayer($who)->getJson('/api/v1/party')->json('invites.0.id');
        $this->postJson("/api/v1/party/invites/$id/accept")->assertOk();
    }

    public function test_inviting_starts_a_party_and_accepting_joins_it(): void
    {
        $a = $this->player([], 'alice');
        $b = $this->player([], 'bob');
        $this->actingAsPlayer($a)->getJson('/api/v1/party')->assertOk()->assertJsonPath('party', null);
        $res = $this->postJson('/api/v1/party/invite', ['name' => 'bob'])->assertOk();
        $this->assertSame(['alice'], array_column($res->json('party.members'), 'name'));
        $this->assertSame(['bob'], $res->json('party.invited'));
        $this->assertTrue(ChatMessage::where('recipient_id', $b->user_id)->where('body', 'like', 'alice invited you%')->exists());

        $inv = $this->actingAsPlayer($b)->getJson('/api/v1/party')->assertJsonPath('invites.0.from', 'alice')->json('invites.0.id');
        $joined = $this->postJson("/api/v1/party/invites/$inv/accept")->assertOk();
        $this->assertSame(['alice', 'bob'], array_column($joined->json('party.members'), 'name'));
        $this->assertSame('alice', $joined->json('party.leader'));
        $this->assertSame([], $joined->json('invites'));
        $this->assertTrue(ChatMessage::where('recipient_id', $a->user_id)->where('body', 'bob joined the party.')->exists());
    }

    public function test_invites_are_refused_for_bots_people_in_parties_and_full_parties(): void
    {
        config(['game.party.max_size' => 2]);
        $a = $this->player([], 'alice');
        $b = $this->player([], 'bob');
        $c = $this->player([], 'carol');
        $bot = $this->player([], 'botty');
        $bot->user->forceFill(['is_bot' => true])->save();

        $this->actingAsPlayer($a)->postJson('/api/v1/party/invite', ['name' => 'botty'])->assertUnprocessable();
        $this->postJson('/api/v1/party/invite', ['name' => 'nobody'])->assertUnprocessable();
        $this->join($a, $b);
        $this->actingAsPlayer($a)->postJson('/api/v1/party/invite', ['name' => 'carol'])->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'full'));
        $this->actingAsPlayer($c)->postJson('/api/v1/party/invite', ['name' => 'bob'])->assertUnprocessable()->assertJsonPath('message', 'bob is already in a party.');
    }

    public function test_party_members_share_experience_from_a_won_hunt(): void
    {
        $hunter = $this->player(['level' => 10, 'atk' => 500, 'def' => 200, 'energy' => 100], 'hunter');
        $mate = $this->player(['level' => 10], 'mate');
        $loner = $this->player(['level' => 10], 'loner');
        $this->join($hunter, $mate);
        $this->face($hunter->fresh(), Enemy::where('is_boss', false)->orderBy('level')->orderBy('rarity')->first());

        $win = $this->actingAsPlayer($hunter)->postJson('/api/v1/hunt/fight')->assertOk()->assertJsonPath('outcome', 'win');
        $xp = $win->json('rewards.xp');
        $this->assertSame((int) round($xp * 0.6), $mate->fresh()->exp - $mate->exp);
        $this->assertSame($loner->exp, $loner->fresh()->exp);
        $this->assertContains('party', array_column($win->json('log'), 'type'));
    }

    public function test_the_leader_role_passes_on_and_the_last_one_out_disbands_it(): void
    {
        $a = $this->player([], 'alice');
        $b = $this->player([], 'bob');
        $c = $this->player([], 'carol');
        $this->join($a, $b);
        $this->join($a, $c);

        $this->actingAsPlayer($b)->postJson('/api/v1/party/kick', ['name' => 'carol'])->assertUnprocessable()->assertJsonPath('message', 'Only the party leader can remove members.');
        $this->actingAsPlayer($a)->postJson('/api/v1/party/leave')->assertOk()->assertJsonPath('party', null);
        $this->actingAsPlayer($b)->getJson('/api/v1/party')->assertJsonPath('party.leader', 'bob');
        $this->postJson('/api/v1/party/kick', ['name' => 'carol'])->assertOk();
        $this->assertNull($c->fresh()->party_id);
        $this->postJson('/api/v1/party/leave')->assertOk();
        $this->assertSame(0, Party::count());
    }
}
