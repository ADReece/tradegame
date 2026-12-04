<?php

namespace Tests\Feature;

use App\Events\PlayerNotice;
use App\Models\Character;
use App\Models\ChatMessage;
use App\Models\Encounter;
use App\Models\Enemy;
use App\Services\Game\HuntService;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class EncounterTest extends TestCase
{
    private function weakest(): Enemy
    {
        return Enemy::where('is_boss', false)->orderBy('level')->orderBy('rarity')->first();
    }

    private function strong(): Enemy
    {
        return Enemy::where('is_boss', false)->where('level', '>=', 40)->orderBy('level')->first();
    }

    private function party(Character ...$members): void
    {
        $this->actingAsPlayer($members[0]);
        foreach (array_slice($members, 1) as $m) {
            $this->postJson('/api/v1/party/invite', ['name' => $m->name()])->assertOk();
        }
        foreach (array_slice($members, 1) as $m) {
            $id = $this->actingAsPlayer($m)->getJson('/api/v1/party')->json('invites.0.id');
            $this->postJson("/api/v1/party/invites/$id/accept")->assertOk();
        }
    }

    public function test_a_wounded_enemy_waits_after_you_lose_and_you_fight_on_from_where_you_left_it(): void
    {
        $enemy = $this->strong();
        $c = $this->player(['level' => 3, 'atk' => 60, 'def' => 1, 'energy' => 100]);
        $e = $this->face($c, $enemy);

        $res = $this->actingAsPlayer($c)->postJson('/api/v1/hunt/fight')->assertOk();
        $this->assertSame('loss', $res->json('outcome'));
        $left = $res->json('encounter.hp');
        $this->assertLessThan($enemy->hp, $left, 'your blows stay landed');
        $this->assertSame($enemy->hp, $res->json('encounter.max_hp'));
        $this->assertSame($e->id, $this->getJson('/api/v1/hunt')->json('encounter.id'), 'it is still there');
        $this->assertSame($left, $this->getJson('/api/v1/hunt')->json('encounter.hp'));
        $this->assertGreaterThan(0, $e->fighters()->value('damage'));
    }

    public function test_party_members_can_join_without_a_call_for_help_and_strangers_cannot(): void
    {
        $finder = $this->player(['energy' => 100], 'finder');
        $mate = $this->player([], 'mate');
        $stranger = $this->player([], 'stranger');
        $this->party($finder, $mate);
        $e = $this->face($finder->fresh(), $this->strong());

        $list = $this->actingAsPlayer($mate)->getJson('/api/v1/encounters')->assertOk()->json('encounters');
        $this->assertSame([$e->id], array_column($list, 'id'));
        $this->assertTrue($list[0]['party']);
        $this->assertSame([], $this->actingAsPlayer($stranger)->getJson('/api/v1/encounters')->json('encounters'));
        $this->postJson("/api/v1/encounters/{$e->id}/join")->assertUnprocessable();

        $join = $this->actingAsPlayer($mate)->postJson("/api/v1/encounters/{$e->id}/join")->assertOk();
        $this->assertEqualsCanonicalizing(['finder', 'mate'], array_column($join->json('encounter.fighters'), 'name'));
        $this->assertTrue($join->json('encounter.can_fight'));
        // The finder hears about it.
        $this->assertTrue(ChatMessage::where('recipient_id', $finder->user_id)->where('body', 'like', '%mate joined your fight%')->exists());
    }

    public function test_calling_for_help_announces_the_fight_and_lets_anyone_join(): void
    {
        $finder = $this->player([], 'finder');
        $stranger = $this->player([], 'stranger');
        $e = $this->face($finder, $this->strong());

        $this->actingAsPlayer($finder)->postJson('/api/v1/hunt/help')->assertOk()->assertJsonPath('encounter.is_public', true)->assertJsonPath('encounter.can_call_help', false);
        $msg = ChatMessage::whereNull('recipient_id')->whereNull('sender_id')->latest('id')->first();
        $this->assertStringContainsString('finder calls for help against', $msg->body);
        $this->assertSame($finder->user_id, $msg->about_user_id);
        $this->postJson('/api/v1/hunt/help')->assertUnprocessable();

        $this->assertSame([$e->id], array_column($this->actingAsPlayer($stranger)->getJson('/api/v1/encounters')->json('encounters'), 'id'));
        $this->postJson("/api/v1/encounters/{$e->id}/join")->assertOk();
        // You can only be in one fight at a time.
        $this->postJson('/api/v1/hunt/search')->assertOk()->assertJsonPath('encounter.id', $e->id);
    }

    public function test_everyone_who_did_their_share_is_rewarded_when_it_falls(): void
    {
        $enemy = $this->weakest();
        $finder = $this->player(['energy' => 100], 'finder');
        $helper = $this->player(['level' => 10, 'atk' => 500, 'def' => 200, 'energy' => 100], 'helper');
        $e = $this->face($finder, $enemy, (int) ceil($enemy->hp / 2));
        $e->fighters()->where('character_id', $finder->id)->update(['damage' => $enemy->hp - $e->hp]);
        $e->update(['is_public' => true]);
        $before = ['finder' => [$finder->fresh()->exp, $finder->fresh()->silver], 'helper' => [$helper->exp, $helper->silver]];
        Event::fake([PlayerNotice::class]);

        $this->actingAsPlayer($helper)->postJson("/api/v1/encounters/{$e->id}/join")->assertOk();
        $win = $this->postJson('/api/v1/hunt/fight')->assertOk();
        $this->assertSame('win', $win->json('outcome'));
        $this->assertNull($win->json('encounter'));
        $this->assertSame('won', $e->fresh()->status);
        $this->assertSame($helper->id, $e->fresh()->killer_id);

        $f = $finder->fresh();
        $this->assertNull($f->encounter_id);
        $this->assertNull($helper->fresh()->encounter_id);
        $this->assertTrue($f->exp > $before['finder'][0] || $f->level > $finder->level, 'finder got experience');
        $this->assertGreaterThan($before['finder'][1], $f->silver, 'finder got their share of the silver');
        $this->assertGreaterThan($before['helper'][1], $helper->fresh()->silver);
        $this->assertGreaterThan(0, $win->json('rewards.xp'));
        $this->assertTrue(ChatMessage::where('recipient_id', $finder->user_id)->where('body', 'like', '%fell to helper%You earned%')->exists());
        $this->assertNull($this->actingAsPlayer($finder)->getJson('/api/v1/hunt')->json('encounter'));
        // The finder's hunt screen is told who won and what they earned (with item names to show).
        Event::assertDispatched(PlayerNotice::class, fn ($n) => $n->user->is($finder->user) && $n->type === 'encounter'
            && $n->data['event'] === 'won' && $n->data['by'] === 'helper' && $n->data['rewards']['silver'] > 0 && is_array($n->data['rewards']['item_names']));
    }

    public function test_a_helper_who_did_too_little_gets_nothing(): void
    {
        $enemy = $this->weakest();
        $finder = $this->player(['level' => 10, 'atk' => 500, 'def' => 200, 'energy' => 100], 'finder');
        $idler = $this->player([], 'idler');
        $e = $this->face($finder, $enemy);
        $e->update(['is_public' => true]);
        $this->actingAsPlayer($idler)->postJson("/api/v1/encounters/{$e->id}/join")->assertOk();
        $before = $idler->fresh();

        $this->actingAsPlayer($finder)->postJson('/api/v1/hunt/fight')->assertOk()->assertJsonPath('outcome', 'win');
        $after = $idler->fresh();
        $this->assertSame([$before->exp, $before->silver], [$after->exp, $after->silver]);
        $this->assertNull($after->encounter_id);
        $this->assertTrue(ChatMessage::where('recipient_id', $idler->user_id)->where('body', 'like', "%didn't do enough damage%")->exists());
    }

    public function test_fleeing_leaves_the_fight_to_the_others_and_the_last_one_out_ends_it(): void
    {
        $finder = $this->player(['energy' => 50], 'finder');
        $helper = $this->player(['energy' => 50], 'helper');
        $e = $this->face($finder, $this->strong());
        $e->update(['is_public' => true]);
        $this->actingAsPlayer($helper)->postJson("/api/v1/encounters/{$e->id}/join")->assertOk();

        $this->actingAsPlayer($finder)->postJson('/api/v1/hunt/flee')->assertOk();
        $this->assertSame('active', $e->fresh()->status);
        $this->assertEquals(['helper'], array_column($this->actingAsPlayer($helper)->getJson('/api/v1/hunt')->json('encounter.fighters'), 'name'));
        $this->postJson('/api/v1/hunt/flee')->assertOk();
        $this->assertSame('gone', $e->fresh()->status);
    }

    public function test_a_fight_is_full_at_the_limit_and_expires_when_left_alone(): void
    {
        config(['game.encounters.max_fighters' => 2]);
        $finder = $this->player([], 'finder');
        $e = $this->face($finder, $this->strong());
        $e->update(['is_public' => true]);
        $this->actingAsPlayer($this->player([], 'second'))->postJson("/api/v1/encounters/{$e->id}/join")->assertOk();
        $this->actingAsPlayer($this->player([], 'third'))->postJson("/api/v1/encounters/{$e->id}/join")->assertUnprocessable()->assertJsonPath('message', 'That fight is full.');

        $this->travel(31)->minutes();
        $this->assertNull($this->actingAsPlayer($finder)->getJson('/api/v1/hunt')->json('encounter'));
        $this->assertNotSame($e->id, $this->postJson('/api/v1/hunt/search')->json('encounter.id'), 'a new search finds something new');
    }

    public function test_bots_walk_away_from_what_they_cannot_kill(): void
    {
        $bot = $this->player(['level' => 1, 'atk' => 1, 'def' => 1, 'hp' => 1, 'energy' => 100]);
        $bot->user->forceFill(['is_bot' => true])->save();
        $hunts = app(HuntService::class);
        $r = $hunts->hunt($bot);
        if ($r['outcome'] !== 'win') {
            $this->assertNull($bot->fresh()->encounter_id);
        }
        $this->assertSame(0, Encounter::where('status', 'active')->whereHas('present', fn ($q) => $q->where('character_id', $bot->id))->count());
    }

    public function test_everyone_in_the_fight_strikes_together_and_counts_in_the_odds(): void
    {
        $enemy = Enemy::where('is_boss', false)->where('level', '<=', 12)->orderByDesc('level')->orderByDesc('rarity')->first();
        $finder = $this->player(['level' => 10, 'atk' => 12, 'def' => 10, 'max_hp' => 120, 'hp' => 120, 'energy' => 100], 'finder');
        $ally = $this->player(['level' => 10, 'atk' => 60, 'def' => 40, 'max_hp' => 400, 'hp' => 400, 'energy' => 100], 'ally');
        $e = $this->face($finder, $enemy);
        $e->update(['is_public' => true]);
        $alone = $this->actingAsPlayer($finder)->getJson('/api/v1/hunt')->json('encounter.odds.win');

        $this->actingAsPlayer($ally)->postJson("/api/v1/encounters/{$e->id}/join")->assertOk();
        $together = $this->actingAsPlayer($finder)->getJson('/api/v1/hunt')->json('encounter.odds.win');
        $this->assertGreaterThan($alone, $together, 'a strong ally raises your chance to win');

        $res = $this->postJson('/api/v1/hunt/fight')->assertOk();
        $messages = implode("\n", array_column($res->json('log'), 'message'));
        $this->assertStringContainsString('Fighting alongside ally', $messages);
        $this->assertStringContainsString('ally hits for', $messages, 'the ally strikes in the same combat log');
        $this->assertGreaterThan(0, (int) $e->fighters()->where('character_id', $ally->id)->value('damage'));
        $this->assertSame(100, (int) $ally->fresh()->energy, "the ally didn't act, so spends no energy");

        // Everyone in the fight sees the bout in its live log, with what the ally dealt alongside.
        $this->assertSame('finder', $res->json('feed.0.name'));
        $this->assertSame(['ally'], array_column($res->json('feed.0.allies'), 'name'));
        $seen = $this->actingAsPlayer($ally)->getJson('/api/v1/hunt')->assertOk();
        $this->assertSame('finder', ($seen->json('encounter.feed') ?? $seen->json('ended.feed'))[0]['name']);
    }

    public function test_everyone_in_the_fight_sees_the_results_when_someone_else_finishes_it(): void
    {
        $enemy = $this->weakest();
        $finder = $this->player(['energy' => 100], 'finder');
        $helper = $this->player(['level' => 10, 'atk' => 500, 'def' => 200, 'energy' => 100], 'helper');
        $idler = $this->player(['energy' => 100], 'idler');
        $e = $this->face($finder, $enemy, (int) ceil($enemy->hp / 2));
        $e->fighters()->where('character_id', $finder->id)->update(['damage' => $enemy->hp - $e->hp]);
        $e->update(['is_public' => true]);
        $this->actingAsPlayer($idler)->postJson("/api/v1/encounters/{$e->id}/join")->assertOk();
        $this->actingAsPlayer($helper)->postJson("/api/v1/encounters/{$e->id}/join")->assertOk();
        $this->postJson('/api/v1/hunt/fight')->assertOk()->assertJsonPath('outcome', 'win');

        // The finder's screen (however late) shows who won and what they got.
        $ended = $this->actingAsPlayer($finder)->getJson('/api/v1/hunt')->assertOk()->json('ended');
        $this->assertSame($e->id, $ended['id']);
        $this->assertSame('helper', $ended['by']);
        $this->assertSame($enemy->name, $ended['enemy']['name']);
        $this->assertTrue($ended['shared']);
        $this->assertGreaterThan(0, $ended['rewards']['silver']);
        $this->assertGreaterThan(0, $ended['rewards']['xp']);
        $this->assertIsArray($ended['rewards']['item_names']);
        $this->assertIsArray($ended['rewards']['loot']);
        $this->assertSame('helper', $ended['feed'][0]['name'], 'the live log shows the final blow');
        // Swinging at it after it fell shows the results too, not an error.
        $this->postJson('/api/v1/hunt/fight')->assertOk()->assertJsonPath('outcome', 'ended')->assertJsonPath('ended.by', 'helper');

        // Someone who did too little is told so.
        $this->actingAsPlayer($idler)->getJson('/api/v1/hunt')->assertJsonPath('ended.shared', false)->assertJsonPath('ended.rewards', null);
        // The killer has their own result already.
        $this->assertNull($this->actingAsPlayer($helper)->getJson('/api/v1/hunt')->json('ended'));

        // Moving on clears it.
        $this->actingAsPlayer($finder)->postJson('/api/v1/hunt/search')->assertOk();
        $this->assertNull($this->getJson('/api/v1/hunt')->json('ended'));
        $this->postJson('/api/v1/hunt/flee')->assertOk();
        $this->postJson('/api/v1/hunt/fight')->assertUnprocessable();
    }
}
