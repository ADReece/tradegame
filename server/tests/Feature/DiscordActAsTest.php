<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

class DiscordActAsTest extends TestCase
{
    private function botToken(): string
    {
        $this->artisan('game:discord-bot-token')->assertSuccessful();
        $bot = User::where('name', 'discord-bot')->firstOrFail();

        return $bot->createToken('test', ['discord:act'])->plainTextToken;
    }

    public function test_the_bot_acts_as_the_linked_player(): void
    {
        $c = $this->player([], 'Linked');
        $c->user->update(['discord_id' => '123456789012345678']);
        $token = $this->botToken();
        $this->withToken($token)->withHeader('X-Discord-User-Id', '123456789012345678')
            ->getJson('/api/v1/character')->assertOk()->assertJsonPath('character.name', 'Linked');
        $this->withToken($token)->withHeader('X-Discord-User-Id', '123456789012345678')
            ->postJson('/api/v1/character/daily')->assertOk();
        $this->assertFalse($c->fresh()->dailyAvailable());
    }

    public function test_unlinked_discord_users_get_a_link_url(): void
    {
        $token = $this->botToken();
        $this->withToken($token)->withHeader('X-Discord-User-Id', '999999999999999999')
            ->getJson('/api/v1/character')->assertForbidden()->assertJsonPath('error', 'not_linked')->assertJsonStructure(['link_url']);
        $this->withToken($token)->getJson('/api/v1/character')->assertForbidden(); // the bot account has no character itself
    }

    public function test_ordinary_player_tokens_cannot_impersonate(): void
    {
        $victim = $this->player([], 'Victim');
        $victim->user->update(['discord_id' => '111111111111111111']);
        $me = $this->player([], 'Sneaky');
        $token = $me->user->createToken('mine', ['play'])->plainTextToken;
        $this->withToken($token)->withHeader('X-Discord-User-Id', '111111111111111111')
            ->getJson('/api/v1/character')->assertOk()->assertJsonPath('character.name', 'Sneaky');
    }
}
