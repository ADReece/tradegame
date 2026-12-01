<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class ApiTokenTest extends TestCase
{
    public function test_a_discord_player_can_make_a_token_on_the_website_and_play_with_it(): void
    {
        $c = $this->player([], 'Discordian');
        $c->user->forceFill(['password' => null, 'discord_id' => '123456789012345678'])->save();

        $made = $this->actingAs($c->user, 'web')->postJson('/api/v1/tokens', ['name' => 'level bot'])->assertCreated();
        $token = $made->json('token');
        $this->assertNotEmpty($token);
        $this->assertSame('level bot', $made->json('tokens.0.name'));
        $this->assertArrayNotHasKey('token', $made->json('tokens.0'), 'the list never shows secrets');

        Auth::forgetGuards();
        $this->withToken($token)->getJson('/api/v1/character')->assertOk()->assertJsonPath('character.name', 'Discordian');
        $this->withToken($token)->postJson('/api/v1/hunt/search')->assertOk();
    }

    public function test_tokens_cannot_be_made_or_revoked_with_a_token_or_by_the_discord_bot(): void
    {
        $c = $this->player([], 'Player');
        $c->user->update(['discord_id' => '123456789012345678']);
        $plain = $c->user->createToken('script', ['play'])->plainTextToken;

        $this->withToken($plain)->postJson('/api/v1/tokens', ['name' => 'more'])->assertForbidden();
        $this->withToken($plain)->deleteJson('/api/v1/tokens/1')->assertForbidden();
        $this->withToken($plain)->getJson('/api/v1/tokens')->assertOk()->assertJsonCount(1, 'tokens');

        Auth::forgetGuards();
        $this->artisan('game:discord-bot-token')->assertSuccessful();
        $bot = User::where('name', 'discord-bot')->firstOrFail()->createToken('test', ['discord:act'])->plainTextToken;
        $this->withToken($bot)->withHeader('X-Discord-User-Id', '123456789012345678')->postJson('/api/v1/tokens', ['name' => 'sneaky'])->assertForbidden();
        $this->assertSame(1, $c->user->tokens()->count());
    }

    public function test_revoking_a_token_signs_it_out_and_there_is_a_limit(): void
    {
        $c = $this->player([], 'Player');
        $token = $this->actingAs($c->user, 'web')->postJson('/api/v1/tokens', ['name' => 'old'])->json('token');
        $id = $c->user->tokens()->value('id');
        $this->deleteJson("/api/v1/tokens/$id")->assertOk()->assertJsonCount(0, 'tokens');
        $this->deleteJson("/api/v1/tokens/$id")->assertNotFound();

        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/v1/tokens', ['name' => "t$i"])->assertCreated();
        }
        $this->postJson('/api/v1/tokens', ['name' => 'one too many'])->assertUnprocessable();

        Auth::forgetGuards();
        $this->app['auth']->guard('web')->logout();
        $this->withToken($token)->getJson('/api/v1/character')->assertUnauthorized();
    }
}
