<?php

namespace Tests\Feature;

use App\Models\AdminAction;
use App\Models\Auction;
use App\Models\Character;
use App\Models\ChatMessage;
use App\Models\Guild;
use App\Models\Item;
use App\Models\User;
use App\Services\Game\InventoryService;
use App\Services\Game\WipeService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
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

    public function test_an_admin_can_wipe_everyone_back_to_level_one(): void
    {
        $admin = $this->admin();
        $rich = $this->player(['level' => 60, 'silver' => 999999, 'gold' => 500], 'Rich');
        User::factory()->create(['name' => 'discord-bot', 'is_bot' => true]);
        $bot = $this->player(['level' => 40], 'Bot');
        $bot->user->forceFill(['is_bot' => true])->save();
        app(InventoryService::class)->give($rich, Item::idByKey('key_cache'), 5);
        Auction::create(['seller_id' => $rich->id, 'item_id' => Item::where('name', 'Iron Sword')->value('id'), 'quantity' => 1, 'starting_bid' => 1, 'buyout' => 10, 'ends_at' => now()->addDay()]);
        $fresh = $this->player([], 'Fresh')->load('inventory', 'equipped');

        $this->actingAs($rich->user, 'web')->postJson('/api/v1/admin/wipe', ['confirm' => 'WIPE'])->assertForbidden();
        $rich->forceFill(['last_seen_at' => now()->subDays(30)])->save();
        Auth::forgetGuards();
        $this->actingAs($admin->user, 'web')->postJson('/api/v1/admin/wipe', [])->assertUnprocessable();
        $this->postJson('/api/v1/admin/wipe', ['confirm' => 'wipe'])->assertUnprocessable();
        $this->withToken('anything')->postJson('/api/v1/admin/wipe', ['confirm' => 'WIPE'])->assertForbidden();
        $this->flushHeaders();
        $this->assertSame(60, $rich->fresh()->level);

        $this->postJson('/api/v1/admin/wipe', ['confirm' => 'WIPE'])->assertOk()->assertJsonPath('wiped.characters', 4)->assertJsonPath('wiped.highest_level', 60);

        $this->assertSame(4, Character::count());
        $this->assertSame([1], Character::distinct()->pluck('level')->all());
        $r = User::where('name', 'Rich')->first()->character;
        $this->assertSame([100, config('game.starter_gold')], [(int) $r->silver, (int) $r->gold]);
        $this->assertSame($fresh->inventory->count(), $r->inventory()->count(), 'only the starter kit is left');
        $this->assertSame($fresh->equipped->count(), $r->equipped()->count());
        $this->assertSame(0, Auction::count());
        $this->assertTrue(User::where('name', 'Bot')->first()->character()->exists(), 'bots get a fresh character too');
        $this->assertFalse(User::where('name', 'discord-bot')->first()->character()->exists(), 'the Discord integration account stays without one');
        $this->assertTrue($r->last_seen_at->lt(now()->subDays(29)), 'last seen is kept');
        $this->assertSame(['characters' => 4, 'highest_level' => 60], AdminAction::where('action', 'wipe')->first()->details);
    }

    public function test_the_wipe_command_needs_confirmation(): void
    {
        $this->player(['level' => 30], 'Vet');
        $this->artisan('game:wipe')->expectsConfirmation('This resets every character to level 1 and deletes all items, currency, auctions, trades and raids. Continue?', 'no')->assertFailed();
        $this->assertSame(30, User::where('name', 'Vet')->first()->character->level);
        $this->artisan('game:wipe --force')->assertSuccessful();
        $this->assertSame(1, User::where('name', 'Vet')->first()->character->level);
    }

    public function test_wipe_clears_guild_chat_but_keeps_world_chat(): void
    {
        $leader = $this->player([], 'Leader');
        $guild = Guild::create(['name' => 'Test Guild', 'tag' => 'TST', 'leader_id' => $leader->id]);
        ChatMessage::create(['sender_id' => $leader->user_id, 'body' => 'hello world']);
        ChatMessage::create(['sender_id' => $leader->user_id, 'guild_id' => $guild->id, 'body' => 'guild secret']);

        app(WipeService::class)->wipe(null);

        $this->assertSame(['hello world'], ChatMessage::pluck('body')->all());
    }

    public function test_wipe_table_list_covers_every_table_referencing_wiped_tables(): void
    {
        $wiped = array_flip(WipeService::WIPED_TABLES);
        foreach (WipeService::WIPED_TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "WipeService::WIPED_TABLES references missing table $table");
        }

        // Every table with a FK to a wiped table must also be wiped (except chat_messages, where guild_id rows are deleted).
        $missing = [];
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if (isset($wiped[$table]) || $table === 'chat_messages') {
                continue;
            }
            foreach (Schema::getForeignKeys($table) as $fk) {
                if (isset($wiped[$fk['foreign_table']])) {
                    $missing[] = "$table -> {$fk['foreign_table']}";
                }
            }
        }
        $this->assertSame([], $missing, 'Add new character/game-state tables to WipeService::WIPED_TABLES');
    }
}
