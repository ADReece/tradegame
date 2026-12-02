<?php

namespace Tests\Feature;

use App\Services\Game\ChatService;
use Tests\TestCase;

class NotificationTest extends TestCase
{
    public function test_game_notices_are_listed_with_an_unread_count_until_read(): void
    {
        $c = $this->player([], 'reader');
        $other = $this->player([], 'other');
        $chat = app(ChatService::class);
        $chat->notify($c->user, 'Your pet is back.');
        $chat->notify($c->user, 'You were attacked.');
        $chat->notify($other->user, 'Not yours.');
        $chat->system('A world boss appeared.'); // world announcements stay in chat

        $r = $this->actingAsPlayer($c)->getJson('/api/v1/notifications')->assertOk();
        $this->assertSame(2, $r->json('unread'));
        $this->assertSame(['You were attacked.', 'Your pet is back.'], array_column($r->json('notifications'), 'text'));

        $this->postJson('/api/v1/notifications/read')->assertOk()->assertJsonPath('unread', 0);
        $this->assertSame(0, $this->getJson('/api/v1/notifications')->json('unread'));
        $chat->notify($c->user, 'Something new.');
        $this->assertSame(1, $this->getJson('/api/v1/notifications')->json('unread'));
    }
}
