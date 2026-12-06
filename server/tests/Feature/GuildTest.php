<?php

namespace Tests\Feature;

use App\Events\ChatMessagePosted;
use App\Models\Character;
use App\Models\ChatMessage;
use App\Models\Enemy;
use App\Models\Guild;
use App\Models\GuildWar;
use App\Models\InventoryItem;
use App\Services\Game\GuildService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GuildTest extends TestCase
{
    use RefreshDatabase;

    private function found(Character $leader, string $name = 'Iron Wolves', string $tag = 'IW'): Guild
    {
        Character::whereKey($leader->id)->update(['silver' => $leader->silver + config('game.guild.create_cost')]);
        $this->actingAsPlayer($leader)->postJson('/api/v1/guild', ['name' => $name, 'tag' => $tag])->assertCreated();

        return Guild::where('tag', strtoupper($tag))->firstOrFail();
    }

    private function join(Character $leader, Character $who): void
    {
        $this->actingAsPlayer($leader)->postJson('/api/v1/guild/invite', ['name' => $who->name()])->assertOk();
        $id = $this->actingAsPlayer($who)->getJson('/api/v1/guild')->json('invites.0.id');
        $this->postJson("/api/v1/guild/invites/$id/accept")->assertOk();
    }

    public function test_founding_costs_silver_and_invites_join_the_guild(): void
    {
        $a = $this->player(['silver' => 100], 'alice');
        $b = $this->player([], 'bob');
        $this->actingAsPlayer($a)->postJson('/api/v1/guild', ['name' => 'Iron Wolves', 'tag' => 'iw'])->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'costs'));
        $g = $this->found($a);
        $this->assertSame(100, $a->fresh()->silver);
        $this->assertSame('IW', $g->tag);
        $this->actingAsPlayer($b)->postJson('/api/v1/guild', ['name' => 'iron wolves', 'tag' => 'XX'])->assertUnprocessable();

        $this->actingAsPlayer($b)->postJson('/api/v1/guild/invite', ['name' => 'alice'])->assertUnprocessable()->assertJsonPath('message', 'You are not in a guild.');
        $this->join($a, $b);
        $view = $this->actingAsPlayer($b)->getJson('/api/v1/guild')->assertOk();
        $view->assertJsonPath('guild.name', 'Iron Wolves')->assertJsonPath('guild.your_rank', 'member')->assertJsonPath('guild.can.invite', false)->assertJsonPath('guild.can.deposit', true)->assertJsonPath('guild.can.withdraw', false);
        $this->assertSame(['alice', 'bob'], array_column($view->json('guild.members'), 'name'));
        $this->assertTrue(ChatMessage::where('guild_id', $g->id)->where('body', 'like', '%bob joined%')->exists());
    }

    public function test_guild_chat_is_only_seen_by_members(): void
    {
        $a = $this->player([], 'alice');
        $b = $this->player([], 'bob');
        $out = $this->player([], 'outsider');
        $g = $this->found($a);
        $this->join($a, $b);

        $this->actingAsPlayer($b)->postJson('/api/v1/chat', ['text' => '/g meet at the mine'])->assertCreated()->assertJsonPath('message.guild', true);
        $this->postJson('/api/v1/chat', ['text' => 'raid tonight', 'channel' => 'guild'])->assertCreated();
        $this->postJson('/api/v1/chat', ['text' => 'hello world'])->assertCreated()->assertJsonPath('message.guild', false);

        $mine = $this->actingAsPlayer($a)->getJson('/api/v1/chat')->assertOk()->assertJsonPath('guild.tag', 'IW');
        $this->assertContains('meet at the mine', array_column($mine->json('messages'), 'text'));
        $only = array_column($this->getJson('/api/v1/chat?only=guild')->json('messages'), 'text');
        $this->assertContains('raid tonight', $only);
        $this->assertNotContains('hello world', $only);

        $theirs = array_column($this->actingAsPlayer($out)->getJson('/api/v1/chat')->assertJsonPath('guild', null)->json('messages'), 'text');
        $this->assertContains('hello world', $theirs);
        $this->assertNotContains('meet at the mine', $theirs);
        $this->postJson('/api/v1/chat', ['text' => '/g hi'])->assertUnprocessable()->assertJsonPath('message', 'You are not in a guild.');
        $this->assertSame(1, ChatMessage::where('guild_id', $g->id)->where('sender_id', $b->user_id)->where('body', 'meet at the mine')->count());
    }

    public function test_guild_members_cannot_attack_each_other(): void
    {
        $a = $this->player(['level' => 10, 'energy' => 100], 'alice');
        $b = $this->player(['level' => 10, 'shield_until' => null], 'bob');
        $this->found($a);
        $this->join($a, $b);
        $this->actingAsPlayer($a)->postJson('/api/v1/players/bob/attack')->assertUnprocessable()->assertJsonPath('message', 'bob is in your guild.');
        $this->getJson('/api/v1/players/bob')->assertOk()->assertJsonPath('player.can_attack', false)->assertJsonPath('player.guild.tag', 'IW');
    }

    public function test_storage_follows_the_leaders_rank_settings(): void
    {
        $a = $this->player([], 'alice');
        $b = $this->player([], 'bob');
        $g = $this->found($a);
        $this->join($a, $b);
        $potion = $this->give($b, 'potion_hp', 3);
        $have = fn () => (int) InventoryItem::where('character_id', $b->id)->where('item_id', $potion->id)->value('quantity');
        $start = $have();

        $this->actingAsPlayer($b)->postJson('/api/v1/guild/storage', ['item_id' => $potion->id, 'quantity' => 2])->assertOk()->assertJsonPath('guild.storage.0.quantity', 2);
        $this->assertSame($start - 2, $have());
        $slot = $g->items()->first()->id;
        $this->postJson("/api/v1/guild/storage/$slot/withdraw", ['quantity' => 1])->assertUnprocessable()->assertJsonPath('message', 'Only the guild leader and officers can take items from storage.');
        $this->postJson('/api/v1/guild/settings', ['withdraw_rank' => 'member'])->assertUnprocessable();

        $this->actingAsPlayer($a)->postJson('/api/v1/guild/settings', ['withdraw_rank' => 'member', 'deposit_rank' => 'officer'])->assertOk();
        $this->actingAsPlayer($b)->postJson("/api/v1/guild/storage/$slot/withdraw", ['quantity' => 2])->assertOk()->assertJsonPath('guild.storage', []);
        $this->assertSame($start, $have());
        $this->postJson('/api/v1/guild/storage', ['item_id' => $potion->id, 'quantity' => 1])->assertUnprocessable()->assertJsonPath('message', 'Only the guild leader and officers can put items in storage.');
        $this->assertSame(['withdraw', 'deposit'], array_column($this->getJson('/api/v1/guild')->json('guild.log'), 'action'));
    }

    public function test_the_tax_takes_a_share_of_hunt_silver_into_the_bank(): void
    {
        $a = $this->player(['level' => 10, 'atk' => 500, 'def' => 200, 'energy' => 100], 'alice');
        $g = $this->found($a);
        $this->actingAsPlayer($a)->postJson('/api/v1/guild/settings', ['tax_pct' => 30])->assertUnprocessable();
        $this->postJson('/api/v1/guild/settings', ['tax_pct' => 20])->assertOk()->assertJsonPath('guild.tax_pct', 20);
        $a = $a->fresh();
        $this->face($a, Enemy::where('is_boss', false)->orderBy('level')->orderBy('rarity')->first());

        $win = $this->postJson('/api/v1/hunt/fight')->assertOk()->assertJsonPath('outcome', 'win');
        $line = collect($win->json('log'))->firstWhere('type', 'silver');
        $bank = (int) $g->fresh()->bank_silver;
        $this->assertSame($line['data']['guild_tax'] ?? $line['guild_tax'] ?? null, $bank);
        $this->assertSame((int) floor(($win->json('rewards.silver') + $bank) * 0.2), $bank, '20% of the gross silver');
        $this->assertSame($a->silver + $win->json('rewards.silver'), $a->fresh()->silver);
        $this->assertSame($bank, (int) $a->fresh()->guild_tax_paid);
    }

    public function test_the_bank_takes_deposits_and_only_allowed_ranks_withdraw(): void
    {
        $a = $this->player([], 'alice');
        $b = $this->player(['silver' => 500], 'bob');
        $g = $this->found($a);
        $this->join($a, $b);
        $this->actingAsPlayer($b)->postJson('/api/v1/guild/bank/deposit', ['amount' => 300])->assertOk()->assertJsonPath('guild.bank_silver', 300);
        $this->postJson('/api/v1/guild/bank/withdraw', ['amount' => 100])->assertUnprocessable()->assertJsonPath('message', 'Only the guild leader can take silver from the bank.');
        $this->actingAsPlayer($a)->postJson('/api/v1/guild/rank', ['name' => 'bob', 'rank' => 'officer'])->assertOk();
        $this->postJson('/api/v1/guild/settings', ['bank_rank' => 'officer'])->assertOk();
        $this->actingAsPlayer($b)->postJson('/api/v1/guild/bank/withdraw', ['amount' => 400])->assertUnprocessable();
        $this->postJson('/api/v1/guild/bank/withdraw', ['amount' => 100])->assertOk()->assertJsonPath('guild.bank_silver', 200);
        $this->assertSame(300, $b->fresh()->silver);
    }

    public function test_wars_widen_the_range_score_wins_and_pay_spoils(): void
    {
        $a = $this->player(['level' => 10, 'atk' => 900, 'def' => 900, 'max_hp' => 9000, 'hp' => 9000, 'energy' => 100], 'alice');
        $d = $this->player(['level' => 18, 'shield_until' => null], 'dave');
        $wolves = $this->found($a);
        $bears = $this->found($d, 'Bears', 'BR');
        $bears->update(['bank_silver' => 1000]);

        $this->actingAsPlayer($a)->postJson('/api/v1/players/dave/attack')->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'within'));
        $this->postJson('/api/v1/guild/wars', ['guild' => 'br'])->assertOk()->assertJsonPath('guild.wars.0.enemy', 'Bears');
        $this->postJson('/api/v1/guild/wars', ['guild' => 'Bears'])->assertUnprocessable();

        $this->postJson('/api/v1/players/dave/attack')->assertOk()->assertJsonPath('outcome', 'win');
        $war = GuildWar::firstOrFail();
        $this->assertSame(1, $war->attacker_wins);

        $war->update(['ends_at' => now()->subMinute()]);
        $this->assertSame(1, app(GuildService::class)->endDueWars());
        $war->refresh();
        $this->assertSame('ended', $war->status);
        $this->assertSame($wolves->id, $war->winner_id);
        $this->assertSame(100, $war->spoils);
        $this->assertSame(900, (int) $bears->fresh()->bank_silver);
        $this->assertSame(100, (int) $wolves->fresh()->bank_silver);
        $this->getJson('/api/v1/guild')->assertJsonPath('guild.wars.0.result', 'won');
    }

    public function test_surrender_hands_the_war_to_the_other_side(): void
    {
        $a = $this->player([], 'alice');
        $d = $this->player([], 'dave');
        $wolves = $this->found($a);
        $this->found($d, 'Bears', 'BR');
        $this->actingAsPlayer($a)->postJson('/api/v1/guild/wars', ['guild' => 'BR'])->assertOk();
        $war = GuildWar::firstOrFail();
        $this->actingAsPlayer($d)->postJson("/api/v1/guild/wars/{$war->id}/surrender")->assertOk()->assertJsonPath('guild.wars.0.result', 'lost');
        $this->assertSame($wolves->id, $war->fresh()->winner_id);
        $this->assertTrue($war->fresh()->surrendered);
    }

    public function test_wars_pick_the_named_guild_and_stop_at_their_deadline(): void
    {
        $a = $this->player([], 'alice');
        $d = $this->player([], 'dave');
        $e = $this->player([], 'erin');
        $this->found($a);
        $this->found($d, 'Bears', 'BR');
        $named = $this->found($e, 'BR2', 'ZZ');
        Guild::whereKey($named->id)->update(['name' => 'Br']);
        $this->actingAsPlayer($a)->postJson('/api/v1/guild/wars', ['guild' => 'Br'])->assertOk()->assertJsonPath('guild.wars.0.enemy', 'Br');

        $war = GuildWar::firstOrFail();
        $war->update(['ends_at' => now()->subMinute()]);
        $this->assertFalse(GuildService::atWar($a->fresh(), $e->fresh()));
        $this->actingAsPlayer($e)->postJson("/api/v1/guild/wars/{$war->id}/surrender")->assertUnprocessable();
        $this->assertSame(1, app(GuildService::class)->endDueWars());
        $this->assertNull($war->fresh()->winner_id);
    }

    public function test_guild_chat_goes_to_members_own_channels_and_whispers_stay_private(): void
    {
        $a = $this->player([], 'alice');
        $b = $this->player([], 'bob');
        $out = $this->player([], 'outsider');
        $g = $this->found($a);
        $this->join($a, $b);

        $channels = array_map(fn ($c) => $c->name, (new ChatMessagePosted(ChatMessage::where('guild_id', $g->id)->firstOrFail()))->broadcastOn());
        $this->assertEqualsCanonicalizing(['private-users.'.$a->user_id, 'private-users.'.$b->user_id], $channels);

        $this->actingAsPlayer($b)->postJson('/api/v1/chat', ['text' => '/g secret', 'to' => 'outsider'])->assertCreated()->assertJsonPath('message.guild', false)->assertJsonPath('message.to', 'outsider');
        $this->assertFalse(ChatMessage::where('guild_id', $g->id)->where('body', '/g secret')->exists());
        $this->assertSame($out->user_id, ChatMessage::where('body', '/g secret')->value('recipient_id'));
    }

    public function test_leadership_passes_on_and_the_last_one_out_keeps_the_guilds_things(): void
    {
        $a = $this->player([], 'alice');
        $b = $this->player([], 'bob');
        $c = $this->player([], 'carol');
        $g = $this->found($a);
        $this->join($a, $b);
        $this->join($a, $c);
        $this->actingAsPlayer($a)->postJson('/api/v1/guild/rank', ['name' => 'carol', 'rank' => 'officer'])->assertOk();
        $this->actingAsPlayer($c)->postJson('/api/v1/guild/kick', ['name' => 'alice'])->assertUnprocessable();
        $this->actingAsPlayer($a)->postJson('/api/v1/guild/leave')->assertOk()->assertJsonPath('guild', null);
        $this->assertSame($c->id, $g->fresh()->leader_id, 'officers come first');
        $this->assertSame('leader', $c->fresh()->guild_rank);

        $this->actingAsPlayer($c)->postJson('/api/v1/guild/kick', ['name' => 'bob'])->assertOk();
        $g->update(['bank_silver' => 250]);
        $potion = $this->give($c, 'potion_hp', 2);
        $have = fn () => (int) InventoryItem::where('character_id', $c->id)->where('item_id', $potion->id)->value('quantity');
        $start = $have();
        $this->postJson('/api/v1/guild/storage', ['item_id' => $potion->id, 'quantity' => 2])->assertOk();
        $silver = $c->fresh()->silver;
        $this->postJson('/api/v1/guild/leave')->assertOk();
        $this->assertNull(Guild::find($g->id));
        $this->assertSame($silver + 250, $c->fresh()->silver);
        $this->assertSame($start, $have());
    }
}
