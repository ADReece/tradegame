<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

class DiscordGuildTest extends TestCase
{
    private function botToken(): string
    {
        $this->artisan('game:discord-bot-token')->assertSuccessful();

        return User::where('name', 'discord-bot')->firstOrFail()->createToken('test', ['discord:act'])->plainTextToken;
    }

    public function test_the_bot_saves_lists_and_forgets_each_servers_channel(): void
    {
        $h = ['Authorization' => 'Bearer '.$this->botToken()];
        $this->putJson('/api/v1/discord/guilds/111111111', ['channel_id' => '222222222', 'guild_name' => 'Spice', 'world_chat' => true, 'set_by' => '333333333'], $h)
            ->assertOk()->assertJsonPath('guild.channel_id', '222222222');
        $this->putJson('/api/v1/discord/guilds/444444444', ['channel_id' => '555555555'], $h)->assertOk();
        // Picking a new channel replaces the old one.
        $this->putJson('/api/v1/discord/guilds/111111111', ['channel_id' => '666666666', 'world_chat' => false], $h)->assertOk();

        $this->getJson('/api/v1/discord/guilds', $h)->assertOk()
            ->assertJsonCount(2, 'guilds')
            ->assertJsonPath('guilds.0', ['guild_id' => '111111111', 'guild_name' => 'Spice', 'channel_id' => '666666666', 'world_chat' => false, 'set_by' => '333333333'])
            ->assertJsonPath('guilds.1.set_by', null)
            ->assertJsonPath('guilds.1.world_chat', false);

        $this->deleteJson('/api/v1/discord/guilds/444444444', [], $h)->assertOk();
        $this->getJson('/api/v1/discord/guilds', $h)->assertJsonCount(1, 'guilds');
        $this->putJson('/api/v1/discord/guilds/111111111', ['channel_id' => 'general'], $h)->assertUnprocessable();
    }

    public function test_players_and_other_tokens_cannot_touch_server_channels(): void
    {
        $c = $this->player();
        $this->actingAsPlayer($c)->getJson('/api/v1/discord/guilds')->assertForbidden();
        $plain = $c->user->createToken('script', ['play'])->plainTextToken;
        $this->putJson('/api/v1/discord/guilds/111111111', ['channel_id' => '222222222'], ['Authorization' => "Bearer $plain"])->assertForbidden();
    }
}
