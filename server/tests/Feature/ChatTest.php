<?php

namespace Tests\Feature;

use App\Events\ChatMessagePosted;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class ChatTest extends TestCase
{
    public function test_world_messages_whispers_and_replies(): void
    {
        Event::fake([ChatMessagePosted::class]);
        $a = $this->player([], 'Alice');
        $b = $this->player([], 'Bob');
        $c = $this->player([], 'Carol');

        $this->actingAsPlayer($a)->postJson('/api/v1/chat', ['text' => 'hello world'])->assertCreated()->assertJsonPath('message.whisper', false);
        $this->postJson('/api/v1/chat', ['text' => '/w Bob secret plan'])->assertCreated()->assertJsonPath('message.to', 'Bob');
        $this->actingAsPlayer($b)->postJson('/api/v1/chat', ['text' => '/r got it'])->assertCreated()->assertJsonPath('message.to', 'Alice');
        $this->postJson('/api/v1/chat', ['text' => 'hi', 'to' => 'Carol'])->assertCreated()->assertJsonPath('message.whisper', true);

        $carol = $this->actingAsPlayer($c)->getJson('/api/v1/chat')->assertOk()->json('messages');
        $this->assertSame(['hello world', 'hi'], array_column($carol, 'text'));
        $bob = $this->actingAsPlayer($b)->getJson('/api/v1/chat?only=whispers')->json('messages');
        $this->assertCount(3, $bob);
        Event::assertDispatched(ChatMessagePosted::class, 4);
    }

    public function test_chat_errors_and_rate_limit(): void
    {
        Event::fake([ChatMessagePosted::class]);
        $a = $this->player([], 'Alice');
        $this->actingAsPlayer($a);
        foreach (['/w Nobody hi' => 'There is nobody called “Nobody”.', '/w Alice hi' => 'Whispering to yourself? Try a diary.', '/dance' => 'Unknown command. Use /w name message to whisper, /r message to reply, or /g message for guild chat.', '/r hi' => 'Nobody has whispered you yet.', '   ' => null] as $text => $msg) {
            $res = $this->postJson('/api/v1/chat', ['text' => $text]);
            $msg ? $res->assertUnprocessable()->assertJsonPath('message', $msg) : $res->assertUnprocessable();
        }
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/chat', ['text' => "msg $i"])->assertCreated();
        }
        $this->postJson('/api/v1/chat', ['text' => 'one more'])->assertUnprocessable()->assertJsonPath('message', 'Slow down a little.');
    }

    public function test_messages_are_plain_text(): void
    {
        Event::fake([ChatMessagePosted::class]);
        $a = $this->player([], 'Alice');
        $this->actingAsPlayer($a)->postJson('/api/v1/chat', ['text' => "<b>hi</b>\u{0007} there"])->assertCreated()->assertJsonPath('message.text', '<b>hi</b> there');
    }
}
