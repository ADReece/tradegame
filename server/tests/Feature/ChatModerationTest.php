<?php

namespace Tests\Feature;

use App\Events\ChatMessagePosted;
use App\Events\ChatMessageRemoved;
use App\Models\AdminAction;
use App\Models\ChatMessage;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class ChatModerationTest extends TestCase
{
    private function admin(string $name = 'Boss')
    {
        $c = $this->player([], $name);
        $c->user->forceFill(['is_admin' => true])->save();

        return $c->fresh(['user']);
    }

    /** Signs in through the website session (admin routes refuse API tokens). */
    private function signIn($c): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($c->user, 'web');
    }

    public function test_players_cannot_moderate(): void
    {
        $a = $this->player([], 'Alice');
        $this->player([], 'Bob');
        $msg = ChatMessage::create(['sender_id' => $a->user_id, 'body' => 'hi']);

        $this->signIn($a);
        $this->deleteJson("/api/v1/admin/chat/{$msg->id}")->assertForbidden();
        $this->postJson('/api/v1/admin/chat/mute', ['player' => 'Bob', 'minutes' => 60])->assertForbidden();
        $this->postJson('/api/v1/admin/chat/unmute', ['player' => 'Bob'])->assertForbidden();
        $this->assertNull($msg->fresh()->hidden_at);
    }

    public function test_an_admin_can_delete_a_message_for_everyone(): void
    {
        Event::fake([ChatMessagePosted::class, ChatMessageRemoved::class]);
        $admin = $this->admin();
        $a = $this->player([], 'Alice');
        $this->signIn($a)->postJson('/api/v1/chat', ['text' => 'rude words'])->assertCreated();
        $this->postJson('/api/v1/chat', ['text' => 'sorry'])->assertCreated();
        $rude = ChatMessage::where('body', 'rude words')->first();

        $this->signIn($admin)->deleteJson("/api/v1/admin/chat/{$rude->id}")->assertOk()->assertJsonPath('id', $rude->id);

        Event::assertDispatched(ChatMessageRemoved::class, fn (ChatMessageRemoved $e) => $e->ids === [$rude->id]);
        $res = $this->signIn($a)->getJson('/api/v1/chat')->assertOk();
        $this->assertSame(['sorry'], array_column($res->json('messages'), 'text'));
        $this->assertSame([$rude->id], $res->json('removed'), 'clients that already show it are told to drop it');
        $log = AdminAction::where('action', 'chat_delete')->sole();
        $this->assertSame($a->user_id, $log->target_id);
        $this->assertSame('rude words', $log->details['text']);
    }

    public function test_muting_blocks_sending_until_it_expires_or_is_lifted(): void
    {
        Event::fake([ChatMessagePosted::class, ChatMessageRemoved::class]);
        $admin = $this->admin();
        $a = $this->player([], 'Alice');
        $this->signIn($a)->postJson('/api/v1/chat', ['text' => 'spam one'])->assertCreated();
        $this->postJson('/api/v1/chat', ['text' => '/w Boss private'])->assertCreated();

        $this->signIn($admin)->postJson('/api/v1/admin/chat/mute', ['player' => 'Alice', 'minutes' => 7, 'reason' => 'spam'])->assertUnprocessable();
        $this->postJson('/api/v1/admin/chat/mute', ['player' => 'Boss', 'minutes' => 60])->assertUnprocessable()->assertJsonPath('message', "You can't mute yourself.");
        $this->postJson('/api/v1/admin/chat/mute', ['player' => 'Nobody', 'minutes' => 60])->assertUnprocessable();
        $this->postJson('/api/v1/admin/chat/mute', ['player' => 'Alice', 'minutes' => 60, 'reason' => 'spam', 'purge' => true])->assertOk();
        $this->getJson('/api/v1/admin/chat')->assertOk()->assertJsonPath('muted.0.name', 'Alice')->assertJsonPath('muted.0.reason', 'spam');

        // Purge removes their world messages but not whispers.
        $this->assertNotNull(ChatMessage::where('body', 'spam one')->value('hidden_at'));
        $this->assertNull(ChatMessage::where('body', 'private')->value('hidden_at'));
        $this->assertSame(1, AdminAction::where('action', 'chat_mute')->sole()->details['removed']);

        $this->signIn($a->fresh());
        $this->postJson('/api/v1/chat', ['text' => 'let me talk'])->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_starts_with($m, 'You are muted until') && str_contains($m, '(spam)'));
        $this->postJson('/api/v1/chat', ['text' => '/w Boss please'])->assertUnprocessable();
        $this->assertNotNull($this->getJson('/api/v1/chat')->json('muted_until'));
        $this->assertTrue(ChatMessage::where('recipient_id', $a->user_id)->whereNull('sender_id')->where('body', 'like', 'You have been muted%')->exists(), 'they are told privately');

        $this->travel(61)->minutes();
        $this->postJson('/api/v1/chat', ['text' => 'back again'])->assertCreated();

        $this->signIn($admin)->postJson('/api/v1/admin/chat/mute', ['player' => 'Alice', 'minutes' => 1440])->assertOk();
        $this->postJson('/api/v1/admin/chat/unmute', ['player' => 'Alice'])->assertOk()->assertJsonPath('message', 'Alice can chat again.');
        $this->postJson('/api/v1/admin/chat/unmute', ['player' => 'Alice'])->assertUnprocessable();
        $this->signIn($a->fresh())->postJson('/api/v1/chat', ['text' => 'thanks'])->assertCreated();
    }

    public function test_admins_cannot_be_muted(): void
    {
        $admin = $this->admin();
        $this->admin('Other');
        $this->signIn($admin)->postJson('/api/v1/admin/chat/mute', ['player' => 'Other', 'minutes' => 60])->assertUnprocessable()->assertJsonPath('message', "Admins can't be muted.");
    }

    public function test_admins_only_remove_world_messages_or_their_own_whispers_and_players_only_learn_of_theirs(): void
    {
        Event::fake([ChatMessagePosted::class, ChatMessageRemoved::class]);
        $admin = $this->admin();
        $a = $this->player([], 'Alice');
        $b = $this->player([], 'Bob');
        $c = $this->player([], 'Carol');
        $private = ChatMessage::create(['sender_id' => $a->user_id, 'recipient_id' => $b->user_id, 'body' => 'secret']);
        $mine = ChatMessage::create(['sender_id' => $a->user_id, 'recipient_id' => $admin->user_id, 'body' => 'to the boss']);

        $this->signIn($admin)->deleteJson("/api/v1/admin/chat/{$private->id}")->assertUnprocessable();
        $this->assertNull($private->fresh()->hidden_at);
        $this->deleteJson("/api/v1/admin/chat/{$mine->id}")->assertOk();

        $this->assertSame([$mine->id], $this->signIn($a)->getJson('/api/v1/chat')->json('removed'));
        $this->assertSame([], $this->signIn($c)->getJson('/api/v1/chat')->json('removed'), 'other people\'s removed whispers stay private');
    }
}
