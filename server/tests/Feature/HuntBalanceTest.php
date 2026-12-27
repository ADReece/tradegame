<?php

namespace Tests\Feature;

use App\Enums\Slot;
use App\Game\Balance;
use App\Game\Combatant;
use App\Models\Character;
use App\Models\Enemy;
use App\Models\Item;
use App\Services\Game\HuntService;
use Tests\TestCase;

/** The hunting difficulty target: only top gear at the creature's level always beats a Mythic. */
class HuntBalanceTest extends TestCase
{
    /** A fully trained level-50 character in the level-44 Epic set and an Epic pet, all at +$plus. */
    private function geared(int $plus, int $level = 50): Character
    {
        $c = $this->player(['level' => $level, 'atk' => $level + 2, 'def' => $level + 2, 'max_hp' => 100 + 10 * $level]);
        $c->equipped()->delete();
        $set = [
            Slot::Weapon->value => "Dune Raider's Khopesh",
            Slot::Shield->value => 'Scarab-shell Shield',
            Slot::Armour->value => 'Priest-wrap Armour',
            Slot::Pet->value => 'Sand Wyrmling',
        ];
        foreach ($set as $slot => $name) {
            $c->equipped()->create(['slot' => $slot, 'item_id' => Item::where('name', $name)->value('id'), 'plus' => $plus, 'pet_level' => $slot === Slot::Pet->value ? $level : 0]);
        }
        $c = $c->fresh(['equipped.item']);
        $c->forceFill(['hp' => $c->effectiveMaxHp()])->save();

        return $c;
    }

    private function winPct(Character $c, Enemy $enemy): int
    {
        config(['game.hunt.check_fights' => 400]);
        $hunts = app(HuntService::class);

        return (new \ReflectionMethod($hunts, 'winPct'))->invoke($hunts, $c->huntCombatant(), $enemy);
    }

    public function test_only_epic_plus_15_at_its_level_always_beats_a_mythic(): void
    {
        $pharaoh = Enemy::where('name', 'Eternal Pharaoh')->firstOrFail(); // level 50, Mythic
        $this->assertSame([50, 6], [$pharaoh->level, $pharaoh->rarity]);

        $this->assertGreaterThanOrEqual(98, $this->winPct($this->geared(15), $pharaoh), 'Epic +15 at its level');
        $this->assertLessThan(85, $this->winPct($this->geared(10), $pharaoh), 'Epic +10 can lose');
        $this->assertLessThan(95, $this->winPct($this->geared(15, 48), $pharaoh), 'two levels under it can lose');
    }

    public function test_a_new_character_beats_the_first_creatures_in_its_starter_kit(): void
    {
        $c = $this->player();
        $me = $c->fresh(['equipped.item'])->huntCombatant();
        foreach (Enemy::where('is_boss', false)->where('rarity', 1)->where('level', '<=', 2)->get() as $e) {
            $this->assertGreaterThanOrEqual(90, $this->winPct($c, $e), $e->name);
        }
        $this->assertGreaterThan(0, $me->atk);
    }

    public function test_hunt_blows_are_cut_by_defence_as_a_share(): void
    {
        $b = app(Balance::class);
        $att = new Combatant('a', 20, 100, 0, 100, 100);
        $soft = new Combatant('s', 20, 0, 0, 100, 100);
        $hard = new Combatant('h', 20, 0, 1000, 100, 100);
        $avg = fn (Combatant $d) => array_sum(array_map(fn () => $b->rollHuntDamage($att, $d)->damage, range(1, 300))) / 300;
        // K = 10 + 5 x 20 = 110: 1000 defence lets through 110/1110 of the blow, never nothing.
        $this->assertEqualsWithDelta(120, $avg($soft), 6);
        $this->assertEqualsWithDelta(120 * 110 / 1110, $avg($hard), 2);
        $this->assertGreaterThan(1, $avg($hard));
    }

    public function test_out_levelled_creatures_hit_harder(): void
    {
        $b = app(Balance::class);
        $me = new Combatant('me', 20, 0, 50, 100, 100);
        $avg = fn (int $lvl) => array_sum(array_map(fn () => $b->rollHuntDamage(new Combatant('e', $lvl, 100, 0, 100, 100), $me)->damage, range(1, 300))) / 300;
        $this->assertGreaterThan($avg(20) * 1.1, $avg(23));
    }

    public function test_gear_tier_levels_match_the_epic_gear(): void
    {
        $levels = Item::where('rarity', 4)->where('slot', Slot::Weapon->value)->where('source', '!=', 'crate')->whereNull('raid_tier')->orderBy('level_req')->pluck('level_req')->unique()->values()->all();
        // Epics start at level 30 (config game.rarity_min_level): every tier from there has its Epic set.
        $this->assertGreaterThanOrEqual(config('game.rarity_min_level.4'), $levels[0]);
        $this->assertSame([], array_values(array_diff(array_filter(config('game.gear_tier_levels'), fn ($l) => $l >= config('game.rarity_min_level.4')), $levels)));
        $this->assertSame(0, Item::where('rarity', '>=', 5)->whereNotIn('source', ['crate', 'shop', 'none', 'gather', 'brew'])->where('level_req', '<', config('game.rarity_min_level.5'))->count(), 'no low-level Legendaries (alchemy reagents and elixirs aside: they are not gear)');
    }
}
