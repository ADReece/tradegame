<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

class AuthTest extends TestCase
{
    public function test_register_creates_a_character_with_the_starter_kit_worn(): void
    {
        $res = $this->postJson('/api/v1/auth/register', ['name' => 'Hero_1', 'email' => 'hero@example.test', 'password' => 'secret123', 'device_name' => 'test'])
            ->assertCreated()->assertJsonStructure(['token', 'user' => ['id', 'name']]);

        $me = $this->withToken($res->json('token'))->getJson('/api/v1/me')->assertOk();
        $me->assertJsonPath('character.name', 'Hero_1')
            ->assertJsonPath('character.level', 1)
            ->assertJsonPath('character.gear.weapon.key', 'bronze_sword')
            ->assertJsonPath('character.gear.shield.key', 'bronze_shield')
            ->assertJsonPath('character.gear.armour.key', 'bronze_armour')
            ->assertJsonPath('character.gold', 500);
        $this->assertSame($me->json('character.max_hp'), $me->json('character.hp'));
        $inv = collect($this->withToken($res->json('token'))->getJson('/api/v1/inventory')->json('items'))->mapWithKeys(fn ($r) => [$r['item']['key'] => $r['quantity']]);
        $this->assertEquals(['potion_hp' => 3, 'key_cache' => 2, 'crate_hunter' => 2], $inv->only(['potion_hp', 'key_cache', 'crate_hunter'])->all());
        $this->assertArrayNotHasKey('password', $me->json('user'));
    }

    public function test_register_validates_names_and_uniqueness(): void
    {
        $this->postJson('/api/v1/auth/register', ['name' => 'no spaces!', 'email' => 'a@example.test', 'password' => 'secret123'])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->player(name: 'Taken');
        $this->postJson('/api/v1/auth/register', ['name' => 'Taken', 'email' => 'b@example.test', 'password' => 'secret123'])
            ->assertJsonValidationErrors('name');
        $this->postJson('/api/v1/auth/register', ['name' => 'Short', 'email' => 'c@example.test', 'password' => 'short'])
            ->assertJsonValidationErrors('password');
    }

    public function test_login_with_name_or_email_returns_a_token(): void
    {
        $c = $this->player(name: 'Logger');
        $c->user->update(['email' => 'logger@example.test', 'password' => 'hunter22']);
        $this->postJson('/api/v1/auth/login', ['name' => 'Logger', 'password' => 'hunter22', 'device_name' => 'cli'])->assertOk()->assertJsonStructure(['token']);
        $this->postJson('/api/v1/auth/login', ['name' => 'LOGGER@example.test', 'password' => 'hunter22', 'device_name' => 'cli'])->assertOk();
        $this->postJson('/api/v1/auth/login', ['name' => 'Logger', 'password' => 'wrong', 'device_name' => 'cli'])->assertJsonValidationErrors('name');
    }

    public function test_bots_cannot_log_in_and_guests_are_rejected(): void
    {
        $bot = User::factory()->create(['name' => 'Botty', 'is_bot' => true, 'password' => 'hunter22']);
        $this->postJson('/api/v1/auth/login', ['name' => 'Botty', 'password' => 'hunter22', 'device_name' => 'x'])->assertJsonValidationErrors('name');
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_logout_revokes_the_token(): void
    {
        $token = $this->postJson('/api/v1/auth/register', ['name' => 'Bye', 'email' => 'bye@example.test', 'password' => 'secret123', 'device_name' => 't'])->json('token');
        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_public_game_info_and_bestiary(): void
    {
        $this->getJson('/api/v1/game')->assertOk()->assertJsonPath('energy.raid', 25)->assertJsonCount(7, 'rarities');
        $zones = $this->getJson('/api/v1/bestiary')->assertOk()->json('zones');
        $this->assertCount(10, $zones);
        $this->assertSame('Greenwood Fringe', $zones[0]['zone']);
    }

    public function test_guests_get_json_401_without_an_accept_header_and_docs_are_public(): void
    {
        $this->get('/api/v1/me')->assertUnauthorized()->assertJsonPath('message', 'Unauthenticated.');
        $this->get('/docs/api.json')->assertOk()->assertJsonPath('info.title', fn ($t) => is_string($t));
    }
}
