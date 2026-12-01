<?php

namespace Tests;

use App\Models\Character;
use App\Models\Item;
use App\Models\User;
use App\Services\Game\CharacterService;
use App\Services\Game\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Sanctum\Sanctum;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    // Content is loaded by a migration, so RefreshDatabase gives every test a full world.

    /** A player with a character (starter kit worn), optionally with stats overridden. */
    protected function player(array $stats = [], ?string $name = null): Character
    {
        $user = User::factory()->create($name ? ['name' => $name] : []);
        $c = app(CharacterService::class)->createFor($user);
        // Tests start from zero gold and no new-player shield; AuthTest and PvpTest check those.
        $c->forceFill(['shield_until' => null, 'gold' => 0])->save();
        if ($stats) {
            $c->fill($stats)->save();
        }

        return $c->fresh(['user']);
    }

    /** Signs in as the character's user with a bearer token. */
    protected function actingAsPlayer(Character $c): static
    {
        Sanctum::actingAs($c->user, ['play']);

        return $this;
    }

    /** Puts $c in an encounter with $enemy, optionally already wounded. */
    protected function face(Character $c, \App\Models\Enemy $enemy, ?int $hp = null): \App\Models\Encounter
    {
        $e = \App\Models\Encounter::create(['enemy_id' => $enemy->id, 'finder_id' => $c->id, 'hp' => $hp ?? $enemy->hp, 'max_hp' => $enemy->hp, 'expires_at' => now()->addMinutes(30)]);
        $e->fighters()->create(['character_id' => $c->id]);
        $c->forceFill(['encounter_id' => $e->id])->save();

        return $e;
    }

    protected function give(Character $c, string $key, int $qty = 1): Item
    {
        $item = Item::byKey($key) ?? Item::where('name', $key)->firstOrFail();
        app(CharacterService::class)->locked($c, fn ($l) => app(InventoryService::class)->give($l, $item->id, $qty));

        return $item;
    }
}
