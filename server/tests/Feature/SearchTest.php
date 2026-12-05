<?php

namespace Tests\Feature;

use App\Models\Enemy;
use App\Models\Item;
use Tests\TestCase;

class SearchTest extends TestCase
{
    public function test_search_finds_players_items_and_creatures_by_name(): void
    {
        $me = $this->player([], 'Searcher');
        $this->player(['level' => 7], 'Swordfish');
        $this->player([], 'Grandsword');
        $enemy = Enemy::where('is_boss', false)->first();

        $res = $this->actingAsPlayer($me)->getJson('/api/v1/search?q=sword')->assertOk();
        // Names starting with the query come first.
        $this->assertSame(['Swordfish', 'Grandsword'], array_column($res->json('players'), 'name'));
        $this->assertSame(7, $res->json('players.0.level'));
        $this->assertFalse($res->json('players.0.is_me'));
        $this->assertNotEmpty($res->json('items'));
        foreach ($res->json('items') as $i) {
            $this->assertStringContainsStringIgnoringCase('sword', $i['name']);
        }
        $this->assertLessThanOrEqual(6, count($res->json('items')));

        $this->getJson('/api/v1/search?q='.urlencode(strtolower($enemy->name)))->assertOk()
            ->assertJsonPath('enemies.0.name', $enemy->name)->assertJsonPath('enemies.0.level', $enemy->level);
        $this->getJson('/api/v1/search?q=searcher')->assertJsonPath('players.0.is_me', true);
        // Wildcards are matched literally.
        $this->player([], 'Night_Wolf');
        $this->player([], 'NightXWolf');
        $this->assertSame(['Night_Wolf'], array_column($this->getJson('/api/v1/search?q=night_w')->json('players'), 'name'));
        $this->getJson('/api/v1/search?q=%25')->assertOk()->assertJsonPath('players', [])->assertJsonPath('items', []);
        $this->getJson('/api/v1/search')->assertUnprocessable();
        $this->assertGreaterThan(0, Item::count());
    }

    public function test_search_needs_sign_in(): void
    {
        $this->getJson('/api/v1/search?q=sword')->assertUnauthorized();
    }
}
