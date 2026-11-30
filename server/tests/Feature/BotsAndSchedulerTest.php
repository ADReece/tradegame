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
}
