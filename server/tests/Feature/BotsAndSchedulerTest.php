<?php

namespace Tests\Feature;

use App\Models\Character;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class BotsAndSchedulerTest extends TestCase
{
    public function test_seeding_bots_and_letting_them_act(): void
    {
        $this->artisan('game:seed-bots', ['count' => 5, 'min' => 5, 'max' => 15])->assertSuccessful();
        $this->assertSame(5, User::where('is_bot', true)->count());
        $bot = Character::whereHas('user', fn ($q) => $q->where('is_bot', true))->first();
        $this->assertNotEmpty($bot->gear());
        $this->assertSame(5, app(\App\Services\Game\BotService::class)->act());
    }

    public function test_scheduled_tasks_run_cleanly(): void
    {
        $this->player(['hp' => 1, 'regen_at' => now()->subMinutes(3)]);
        $this->assertSame(0, Artisan::call('schedule:test', ['--name' => 'game:regen']));
        foreach (['game:auctions', 'game:raid-events', 'game:bots', 'game:world-boss', 'game:chat-prune'] as $task) {
            $this->assertSame(0, Artisan::call('schedule:test', ['--name' => $task]), $task);
        }
        $this->assertGreaterThan(1, Character::first()->hp);
    }

    public function test_grant_gold_command(): void
    {
        $c = $this->player([], 'Jokr');
        $this->artisan('game:grant-gold', ['name' => 'Jokr', 'amount' => 10000])->assertSuccessful();
        $this->assertSame(10000, (int) $c->fresh()->gold);
    }

    public function test_bots_in_every_bracket_wear_random_gear_no_rarer_than_rare(): void
    {
        $this->artisan('game:seed-bots', ['count' => 2, '--brackets' => 25])->assertSuccessful();
        $bots = Character::with('equipped.item')->whereHas('user', fn ($q) => $q->where('is_bot', true))->get();
        $this->assertGreaterThanOrEqual(10, $bots->count(), 'two per bracket, give or take a name clash');
        foreach ([[1, 25], [26, 50], [126, 150]] as [$lo, $hi]) {
            $this->assertTrue($bots->contains(fn ($b) => $b->level >= $lo && $b->level <= $hi), "a bot in $lo-$hi");
        }
        $slots = [];
        foreach ($bots as $b) {
            $this->assertGreaterThanOrEqual(3, $b->equipped->count(), 'weapon, shield and armour at least');
            foreach ($b->equipped as $e) {
                $this->assertLessThanOrEqual(3, $e->item->rarity, "{$e->item->name} on a bot");
                $this->assertTrue($b->meetsRequirement($e->item), "{$b->name()} can wear {$e->item->name}");
                $slots[$e->slot] = true;
            }
            $this->assertSame(0, $b->inventory()->whereHas('item', fn ($q) => $q->where('rarity', '>', 3))->count());
        }
        $this->assertArrayHasKey(4, $slots, 'some bots have pets');
        $this->assertArrayHasKey(6, $slots, 'some bots have trinkets');
    }

    public function test_bots_never_keep_loot_above_rare(): void
    {
        config(['game.hunt.min_win_pct' => 0]);
        $this->artisan('game:seed-bots', ['count' => 1, 'min' => 60, 'max' => 60])->assertSuccessful();
        $bot = Character::whereHas('user', fn ($q) => $q->where('is_bot', true))->firstOrFail();
        $bot->forceFill(['atk' => 5000, 'def' => 5000, 'energy' => 100000, 'max_energy' => 100000])->save();
        $hunts = app(\App\Services\Game\HuntService::class);
        for ($i = 0; $i < 40; $i++) {
            $hunts->hunt($bot->fresh());
        }
        $this->assertSame(0, $bot->inventory()->whereHas('item', fn ($q) => $q->where('rarity', '>', 3))->count());
    }
}
