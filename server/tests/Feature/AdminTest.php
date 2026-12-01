<?php

namespace Tests\Feature;

use App\Models\AdminAction;
use App\Models\ChatMessage;
use App\Models\Item;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class AdminTest extends TestCase
{
    private function admin(string $name = 'Boss')
    {
        $c = $this->player([], $name);
        $c->user->forceFill(['is_admin' => true])->save();

        return $c->fresh(['user']);
    }

    public function test_an_admin_can_heal_and_kill_a_player(): void
    {
        $admin = $this->admin();
        $target = $this->player(['hp' => 5, 'energy' => 2], 'Swoopy');

        $this->actingAs($admin->user, 'web')->postJson('/api/v1/admin/heal', ['player' => 'Swoopy'])->assertOk()->assertJsonPath('message', 'Healed Swoopy to full health and energy.');
        $t = $target->fresh();
        $this->assertSame($t->effectiveMaxHp(), $t->hp);
        $this->assertSame($t->max_energy, $t->energy);

        $this->postJson('/api/v1/admin/kill', ['player' => 'Swoopy'])->assertOk();
        $this->assertSame(0, $target->fresh()->hp);

        $this->assertSame(['heal', 'kill'], AdminAction::orderBy('id')->pluck('action')->all());
        $this->assertSame(2, ChatMessage::where('recipient_id', $target->user_id)->whereNull('sender_id')->count(), 'the player is told privately');
    }

    public function test_an_admin_can_give_currency_keys_and_crates(): void
    {
        $admin = $this->admin();
        $target = $this->player(['silver' => 100, 'gold' => 0], 'Swoopy');
        $this->actingAs($admin->user, 'web');

        $this->postJson('/api/v1/admin/give', ['player' => 'Swoopy', 'what' => 'silver', 'amount' => 5000])->assertOk();
        $this->postJson('/api/v1/admin/give', ['player' => 'Swoopy', 'what' => 'gold', 'amount' => 250])->assertOk();
        $before = $target->quantityOf(Item::byKey('key_cache')->id);
        $this->postJson('/api/v1/admin/give', ['player' => 'Swoopy', 'what' => 'key_cache', 'amount' => 3])->assertOk()->assertJsonPath('message', 'Gave 3 × Cache Key to Swoopy.');
        $this->postJson('/api/v1/admin/give', ['player' => 'Swoopy', 'what' => 'crate_gilded', 'amount' => 2])->assertOk();

        $t = $target->fresh();
        $this->assertSame(5100, (int) $t->silver);
        $this->assertSame(250, (int) $t->gold);
        $this->assertSame($before + 3, $t->quantityOf(Item::byKey('key_cache')->id));
        $row = $t->inventory()->where('item_id', Item::byKey('crate_gilded')->id)->first();
        $this->assertSame(2, (int) $row->quantity);
        $this->assertSame(2, (int) $row->bound_quantity, 'gifted items are bound');

        $this->postJson('/api/v1/admin/give', ['player' => 'Swoopy', 'what' => 'gold', 'amount' => 100_001])->assertUnprocessable();
        $this->postJson('/api/v1/admin/give', ['player' => 'Swoopy', 'what' => 'nonsense', 'amount' => 1])->assertUnprocessable();
        $this->postJson('/api/v1/admin/give', ['player' => 'Nobody', 'what' => 'gold', 'amount' => 1])->assertUnprocessable();

        $index = $this->getJson('/api/v1/admin')->assertOk();
        $this->assertContains('crate_gilded', array_column($index->json('giftables'), 'key'));
        $this->assertSame('give', $index->json('log.0.action'));
    }

    public function test_players_and_api_tokens_cannot_use_admin_tools(): void
    {
        $player = $this->player([], 'Cheeky');
        $this->actingAs($player->user, 'web')->postJson('/api/v1/admin/give', ['player' => 'Cheeky', 'what' => 'gold', 'amount' => 999])->assertForbidden();
        $this->getJson('/api/v1/admin')->assertForbidden();
        $this->getJson('/api/v1/me')->assertJsonPath('user.is_admin', false);

        $admin = $this->admin();
        $token = $admin->user->createToken('script', ['play'])->plainTextToken;
        Auth::forgetGuards();
        $this->withToken($token)->postJson('/api/v1/admin/heal', ['player' => 'Boss'])->assertForbidden();
        $this->assertSame(0, AdminAction::count());
        $this->assertSame(0, (int) $player->fresh()->gold);
    }

    public function test_an_admin_can_use_the_discord_bot(): void
    {
        $admin = $this->admin();
        $admin->user->update(['discord_id' => '123456789012345678']);
        $target = $this->player(['hp' => 1], 'Swoopy');
        $this->artisan('game:discord-bot-token')->assertSuccessful();
        $bot = User::where('name', 'discord-bot')->firstOrFail()->createToken('test', ['discord:act'])->plainTextToken;

        $this->withToken($bot)->withHeader('X-Discord-User-Id', '123456789012345678')->postJson('/api/v1/admin/heal', ['player' => 'Swoopy'])->assertOk();
        $this->assertSame($target->fresh()->effectiveMaxHp(), $target->fresh()->hp);
    }

    public function test_the_console_command(): void
    {
        $target = $this->player(['hp' => 1], 'Swoopy');
        $this->artisan('game:admin', ['action' => 'heal', 'player' => 'Swoopy'])->assertSuccessful();
        $this->artisan('game:admin', ['action' => 'give', 'player' => 'Swoopy', 'what' => 'gold', 'amount' => 50])->assertSuccessful();
        $this->artisan('game:admin', ['action' => 'promote', 'player' => 'Swoopy'])->assertSuccessful();
        $this->artisan('game:admin', ['action' => 'give', 'player' => 'Swoopy', 'what' => 'unicorn'])->assertFailed();

        $t = $target->fresh(['user']);
        $this->assertSame(50, (int) $t->gold);
        $this->assertTrue($t->user->is_admin);
        $this->assertNull(AdminAction::first()->admin_id, 'console actions are logged without an admin');
    }
}
