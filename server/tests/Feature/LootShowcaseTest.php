<?php

namespace Tests\Feature;

use App\Models\Character;
use App\Models\Enemy;
use App\Models\Item;
use App\Models\LootDrop;
use App\Models\User;
use App\Services\Game\BotService;
use App\Services\Game\HuntService;
use Tests\TestCase;

/** Good hunting loot is shown off; low levels are kept stocked with bots. */
class LootShowcaseTest extends TestCase
{
    private function loot(Character $c, int $rarity): Item
    {
        $item = Item::where('slot', 1)->where('rarity', $rarity)->whereIn('source', ['drop', 'crate'])->firstOrFail();
        $enemy = Enemy::where('is_boss', false)->firstOrFail();
        (new \ReflectionMethod(HuntService::class, 'showOff'))->invoke(app(HuntService::class), $c, $enemy, $item);

        return $item;
    }

    public function test_rare_drops_join_the_big_pulls_and_epic_ones_are_announced(): void
    {
        $c = $this->player([], 'Lucky');
        $this->loot($c, 2);
        $rare = $this->loot($c, 3);
        $this->assertSame(1, LootDrop::count(), 'uncommon is not logged');
        $this->assertDatabaseMissing('chat_messages', ['body' => "✨ Lucky looted a Rare {$rare->name} from the ".Enemy::where('is_boss', false)->first()->name.'!']);

        $epic = $this->loot($c, 4);
        $enemy = Enemy::where('is_boss', false)->first()->name;
        $this->assertDatabaseHas('chat_messages', ['body' => "✨ Lucky looted an Epic {$epic->name} from the {$enemy}!"]);

        $pulls = $this->actingAsPlayer($c)->getJson('/api/v1/crates')->assertOk()->json('recent_pulls');
        $this->assertSame([$epic->name, $rare->name], array_column(array_column($pulls, 'item'), 'name'), 'newest first');
        $this->assertTrue($pulls[0]['looted']);
        $this->assertSame($enemy, $pulls[0]['from']);
        $this->assertSame('Lucky', $pulls[0]['player']);
    }

    private function bots(int $min, int $max): int
    {
        return Character::whereHas('user', fn ($q) => $q->where('is_bot', true))->whereBetween('level', [$min, $max])->count();
    }

    public function test_low_level_bots_are_topped_up_where_players_are_active(): void
    {
        config(['game.bots.topup' => ['max_level' => 10, 'bracket' => 5, 'min' => 4, 'active_hours' => 24, 'per_run' => 3]]);
        $this->player(['level' => 2, 'last_seen_at' => now()]);
        $this->player(['level' => 8, 'last_seen_at' => now()->subDays(3)]); // gone quiet: no bots for 6-10
        $this->player(['level' => 20, 'last_seen_at' => now()]);            // above the low levels
        $bots = app(BotService::class);

        $this->assertSame(['1-5' => 3], $bots->topUp(), 'at most per_run at a time');
        $this->assertSame(['1-5' => 1], $bots->topUp());
        $this->assertSame([], $bots->topUp(), 'stocked');
        $this->assertSame(4, $this->bots(1, 5));
        $this->assertSame(0, $this->bots(6, 10));
        $this->assertSame(0, $this->bots(11, 99));

        // Bots alone don't count as players to stock for.
        $this->assertSame(4, User::where('is_bot', true)->count());
    }
}
