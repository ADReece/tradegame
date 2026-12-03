<?php

namespace Tests\Feature;

use App\Models\CrateOpening;
use App\Models\Item;
use App\Services\Game\CharacterService;
use App\Services\Game\DailyBoardService;
use Tests\TestCase;

class DailyBoardTest extends TestCase
{
    public function test_todays_experience_rating_and_pulls_are_ranked(): void
    {
        $a = $this->player(['level' => 5], 'alice');
        $b = $this->player(['level' => 5], 'bob');
        $chars = app(CharacterService::class);
        $chars->addExp($a, 40);
        $chars->addExp($a, 20);
        $chars->addExp($b, 90);
        app(DailyBoardService::class)->addRating($a, 12);
        app(DailyBoardService::class)->addRating($b, -12);
        $crate = Item::where('slot', \App\Enums\Slot::Crate->value)->firstOrFail();
        $common = Item::where('rarity', 1)->where('slot', '<>', \App\Enums\Slot::Crate->value)->firstOrFail();
        $rare = Item::where('rarity', '>=', 4)->where('slot', '<>', \App\Enums\Slot::Crate->value)->firstOrFail();
        CrateOpening::create(['character_id' => $a->id, 'crate_item_id' => $crate->id, 'item_id' => $common->id, 'rarity' => $common->rarity]);
        CrateOpening::create(['character_id' => $b->id, 'crate_item_id' => $crate->id, 'item_id' => $rare->id, 'rarity' => $rare->rarity]);
        // Yesterday's gains don't count.
        \Illuminate\Support\Facades\DB::table('daily_stats')->insert(['character_id' => $a->id, 'day' => now()->utc()->subDay()->toDateString(), 'xp' => 99999]);

        $r = $this->actingAsPlayer($a)->getJson('/api/v1/leaderboard/daily')->assertOk();
        $this->assertSame(['bob', 'alice'], array_column($r->json('xp'), 'name'));
        $this->assertSame([90, 60], array_column($r->json('xp'), 'value'));
        $this->assertTrue($r->json('xp.1.is_me'));
        $this->assertSame(['alice'], array_column($r->json('rating'), 'name'), 'only gains are listed');
        $this->assertSame($rare->name, $r->json('pulls.0.item'), 'the rarest pull first');
        $this->assertSame('bob', $r->json('pulls.0.name'));
    }

    public function test_pvp_records_rating_gained_and_lost(): void
    {
        $a = $this->player(['level' => 10, 'atk' => 900, 'def' => 900, 'max_hp' => 9000, 'hp' => 9000, 'energy' => 100], 'striker');
        $d = $this->player(['level' => 11, 'shield_until' => null], 'target'); // above the striker: no counter window
        $this->actingAsPlayer($a)->postJson('/api/v1/players/target/attack')->assertOk()->assertJsonPath('outcome', 'win');
        $gain = (int) $a->fresh()->rating - (int) $a->rating;
        $this->assertGreaterThan(0, $gain);
        $this->assertSame($gain, (int) \Illuminate\Support\Facades\DB::table('daily_stats')->where('character_id', $a->id)->value('rating'));
        $this->assertSame(-$gain, (int) \Illuminate\Support\Facades\DB::table('daily_stats')->where('character_id', $d->id)->value('rating'));
    }
}
