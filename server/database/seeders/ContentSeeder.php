<?php

namespace Database\Seeders;

use App\Enums\Slot;
use App\Enums\UseAction;
use App\Game\Balance;
use App\Models\Enemy;
use App\Models\Item;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;

/**
 * Game content: enemies to level 120 across ten zones, raid bosses, thirteen
 * gear tiers, pets and trinkets at every rarity, crates, keys and potions.
 * Idempotent: rows are matched by name and updated in place.
 */
class ContentSeeder extends Seeder
{
    /** Item keys the code relies on, by item name. */
    private const KEYS = [
        'Bronze Sword' => 'bronze_sword',
        'Bronze Kite Shield' => 'bronze_shield',
        'Bronze Mail' => 'bronze_armour',
    ];

    public int $items = 0;

    public int $enemies = 0;

    public function run(): void
    {
        $rarityMult = config('game.item_rarity_mult');
        $perLevel = config('game.gear_stat_per_level');
        $petPerLevel = config('game.pet_stat_per_level');
        $item = function (array $i) use ($rarityMult): void {
            $key = $i['key'] ?? self::KEYS[$i['name']] ?? null;
            // No rarity below its minimum level (config game.rarity_min_level): a gear, pet or trinket
            // too low for its rarity is made the rarest that exists there, its stats scaled to match.
            // Crate prizes are capped by the opener's level instead.
            $source = $i['source'] ?? 'drop';
            if ((int) $i['rarity'] >= 1 && ! in_array($source, ['crate', 'shop', 'none', 'gather', 'brew'], true)) {
                $cap = Balance::capRarity((int) $i['rarity'], (int) ($i['level_req'] ?? 1));
                if ($cap < (int) $i['rarity']) {
                    $scale = $rarityMult[$cap] / $rarityMult[(int) $i['rarity']];
                    foreach (['atk', 'def', 'hp'] as $s) {
                        $i[$s] = (int) round(($i[$s] ?? 0) * $scale);
                    }
                    $i['rarity'] = $cap;
                }
            }
            Item::updateOrCreate(['name' => $i['name']], [
                'key' => $key,
                'rarity' => (int) $i['rarity'],
                'slot' => (int) $i['slot'],
                'level_req' => (int) ($i['level_req'] ?? 1),
                'atk' => (int) ($i['atk'] ?? 0),
                'def' => (int) ($i['def'] ?? 0),
                'hp' => (int) ($i['hp'] ?? 0),
                'use_action' => (int) ($i['use'] ?? UseAction::Wear->value),
                'effects' => ! empty($i['effects']) ? $i['effects'] : null,
                'description' => $i['description'] ?? null,
                'source' => $i['source'] ?? 'drop',
                'crate_tier' => $i['crate_tier'] ?? null,
            ] + (isset($i['raid_tier']) ? ['raid_tier' => $i['raid_tier']] : []));
            $this->items++;
        };

        $enemy = function (string $name, int $level, int $rarity, string $zone, bool $boss = false, int $bonusXp = 0): void {
            Enemy::updateOrCreate(['name' => $name], Balance::enemyStats($level, $rarity, $boss) + [
                'level' => $level, 'rarity' => $rarity, 'zone' => $zone, 'is_boss' => $boss, 'bonus_xp' => $bonusXp,
            ]);
            $this->enemies++;
        };

        // ===========================================================================
        // Consumables, crates and keys
        // ===========================================================================
        $item(['name' => 'Health Potion', 'key' => 'potion_hp', 'rarity' => 0, 'slot' => Slot::Consumable->value, 'use' => UseAction::Consume->value, 'effects' => ['hp_pct' => 35], 'description' => 'A bitter red draught.', 'source' => 'shop']);
        $item(['name' => 'Energy Potion', 'key' => 'potion_energy', 'rarity' => 0, 'slot' => Slot::Consumable->value, 'use' => UseAction::Consume->value, 'effects' => ['energy' => 40], 'description' => 'Fizzes on the tongue.', 'source' => 'shop']);
        $item(['name' => 'Greater Health Potion', 'key' => 'potion_hp_greater', 'rarity' => 0, 'slot' => Slot::Consumable->value, 'use' => UseAction::Consume->value, 'effects' => ['hp_pct' => 100], 'description' => 'Restores you completely.', 'source' => 'shop']);
        $item(['name' => 'Greater Energy Potion', 'key' => 'potion_energy_greater', 'rarity' => 0, 'slot' => Slot::Consumable->value, 'use' => UseAction::Consume->value, 'effects' => ['energy' => 100], 'description' => 'Like three nights of sleep.', 'source' => 'shop']);

        $item(['name' => 'Cache Key', 'key' => 'key_cache', 'rarity' => 3, 'slot' => Slot::Key->value, 'use' => UseAction::None->value, 'description' => 'Opens any crate. Sold for gold, won in raids.', 'source' => 'shop']);
        $item(['name' => "Hunter's Cache", 'key' => 'crate_hunter', 'rarity' => 2, 'slot' => Slot::Crate->value, 'use' => UseAction::Open->value, 'description' => 'Dropped by creatures below level 25. Pets and trinkets inside.', 'source' => 'none']);
        $item(['name' => "Warlord's Cache", 'key' => 'crate_warlord', 'rarity' => 3, 'slot' => Slot::Crate->value, 'use' => UseAction::Open->value, 'description' => 'Dropped by creatures of level 25 to 59. Better odds, more exclusives.', 'source' => 'none']);
        $item(['name' => 'Voidbound Cache', 'key' => 'crate_void', 'rarity' => 4, 'slot' => Slot::Crate->value, 'use' => UseAction::Open->value, 'description' => 'Dropped by creatures of level 60 and above, and by raids.', 'source' => 'none']);
        $item(['name' => 'Gilded Cache', 'key' => 'crate_gilded', 'rarity' => 5, 'slot' => Slot::Crate->value, 'use' => UseAction::Open->value, 'description' => 'Won by top raiders. The best odds of any crate.', 'source' => 'none']);

        // Alchemy: reagents (from pets and expeditions) and the elixirs brewed from them (config game.alchemy).
        foreach (config('game.alchemy.reagents') as $key => $r) {
            $item(['name' => $r['name'], 'key' => $key, 'rarity' => $r['rarity'], 'slot' => Slot::Reagent->value, 'use' => UseAction::None->value, 'description' => $r['description'], 'source' => 'gather']);
        }
        foreach (config('game.alchemy.recipes') as $key => $r) {
            $item(['name' => $r['name'], 'key' => $key, 'rarity' => $r['rarity'], 'slot' => Slot::Consumable->value, 'use' => UseAction::Consume->value,
                'effects' => ['buff' => $r['effects'], 'buff_minutes' => $r['minutes']], 'description' => 'An alchemist\'s elixir. Brewed at the Alchemy bench.', 'source' => 'brew']);
        }

        // ===========================================================================
        // Gear: 13 tiers, generated from the balance curves
        // ===========================================================================
        $gearStats = function (int $slot, int $level, int $rarity, float $atkTilt = 1, float $defTilt = 1, float $hpTilt = 1) use ($rarityMult, $perLevel): array {
            $m = $rarityMult[$rarity];
            $L = max(1, $level);
            $c = $perLevel[match ($slot) {
                Slot::Weapon->value => 'weapon',
                Slot::Shield->value => 'shield',
                default => 'armour',
            }];
            [$a, $d, $h] = [$c['atk'], $c['def'], $c['hp']];
            return [
                'atk' => (int)max(0, round($L * $a * $m * $atkTilt)),
                'def' => (int)max(0, round($L * $d * $m * $defTilt)),
                'hp' => (int)max(0, round($L * $h * $m * $hpTilt)),
            ];
        };

        // Tier levels must match config(game.gear_tier_levels): hunt creatures are sized to them.
        $tiers = [
            // material, level, [epic weapon, epic shield, epic armour], [legendary weapon, shield, armour]
            ['Bronze', 1, ['Woodsman\'s Cleaver', 'Rootbark Buckler', 'Poacher\'s Jerkin'], ['Greenwood Sickle', 'Heartwood Ward', 'Mantle of the Fringe']],
            ['Iron', 5, ['Bandit King\'s Sabre', 'Wolfhide Targe', 'Brigand\'s Coat'], ['Howling Edge', 'Wolf Lord\'s Guard', 'Pelt of the Alpha']],
            ['Steel', 10, ['Marsh Reaver', 'Leech-scale Shield', 'Bogwalker Mail'], ['Witchbane', 'Mire Warden\'s Aegis', 'Drowned Knight\'s Plate']],
            ['Mithril', 15, ['Hydra\'s Tooth', 'Scaled Bulwark', 'Thornweave Hauberk'], ['Hydra\'s Regret', 'Nine-Headed Wall', 'Matriarch\'s Scales']],
            ['Adamant', 20, ['Gravedigger\'s Spade', 'Ossuary Shield', 'Ghoulbone Harness'], ['Lichbane', 'Pale Monarch\'s Guard', 'Shroud of the Catacombs']],
            ['Runic', 27, ['Deepmine Pick', 'Kobold King\'s Wall', 'Tunnel Warden\'s Plate'], ['Mountainsplitter', 'Behemoth\'s Hide', 'Heart of the Mountain Plate']],
            ['Dragonbone', 35, ['Basilisk Fang', 'Petrified Shield', 'Salamander-scale Coat'], ['Stoneglare', 'Ironpeak Rampart', 'Molten Carapace']],
            ['Obsidian', 44, ['Dune Raider\'s Khopesh', 'Scarab-shell Shield', 'Priest-wrap Armour'], ['Sunscorch Scimitar', 'Sphinx\'s Riddle', 'Pharaoh\'s Burial Plate']],
            ['Starforged', 54, ['Rime Cleaver', 'Yeti-hide Targe', 'Revenant\'s Frostplate'], ['Winter\'s Last Word', 'Wall of the Frost Giant', 'Aurora Mantle']],
            ['Voidsteel', 65, ['Cinder Drake Glaive', 'Obsidian Golem\'s Face', 'Magma-forged Mail'], ['Phoenix Talon', 'Pyroclast Bulwark', 'Titan\'s Ember Plate']],
            ['Celestial', 77, ['Nightmare\'s Edge', 'Cultist\'s Black Mirror', 'Dread Knight\'s Plate'], ['Abyssal Warden\'s Scythe', 'Hollow God\'s Shell', 'Shadow Dragon Scale']],
            ['Primordial', 90, ['Comet Hawk Talon', 'Guardian\'s Star Disc', 'Seraph\'s Fallen Plate'], ['Dawnbringer', 'Archon\'s Halo', 'Leviathan Star-scale']],
            ['Eternal', 105, ['Entropy Blade', 'Null Titan\'s Wall', 'Paradox Plate'], ['Edge of the Unmade', 'Singularity Ward', 'Worldeater Carapace']],
        ];

        foreach ($tiers as [$mat, $lvl, $epic, $legendary]) {
            $w = fn($rarity, $at = 1, $dt = 1, $ht = 1) => $gearStats(Slot::Weapon->value, $lvl, $rarity, $at, $dt, $ht);
            $s = fn($rarity, $at = 1, $dt = 1, $ht = 1) => $gearStats(Slot::Shield->value, $lvl, $rarity, $at, $dt, $ht);
            $a = fn($rarity, $at = 1, $dt = 1, $ht = 1) => $gearStats(Slot::Armour->value, $lvl, $rarity, $at, $dt, $ht);
            $lq = max(1, $lvl);
            // Common
            $item(['name' => "$mat Sword", 'rarity' => 1, 'slot' => Slot::Weapon->value, 'level_req' => $lq] + $w(1));
            $item(['name' => "$mat Axe", 'rarity' => 1, 'slot' => Slot::Weapon->value, 'level_req' => $lq] + $w(1, 1.2, 0.5, 0.6));
            $item(['name' => "$mat Spear", 'rarity' => 1, 'slot' => Slot::Weapon->value, 'level_req' => $lq] + $w(1, 1.0, 1.6, 0.8));
            $item(['name' => "$mat Buckler", 'rarity' => 1, 'slot' => Slot::Shield->value, 'level_req' => $lq] + $s(1, 1.5, 0.8, 0.8));
            $item(['name' => "$mat Kite Shield", 'rarity' => 1, 'slot' => Slot::Shield->value, 'level_req' => $lq] + $s(1));
            $item(['name' => "$mat Mail", 'rarity' => 1, 'slot' => Slot::Armour->value, 'level_req' => $lq] + $a(1));
            $item(['name' => "$mat Plate", 'rarity' => 1, 'slot' => Slot::Armour->value, 'level_req' => $lq] + $a(1, 0.5, 1.15, 1.2));
            // Uncommon
            $item(['name' => "Fine $mat Sword", 'rarity' => 2, 'slot' => Slot::Weapon->value, 'level_req' => $lq] + $w(2));
            $item(['name' => "Fine $mat Axe", 'rarity' => 2, 'slot' => Slot::Weapon->value, 'level_req' => $lq] + $w(2, 1.2, 0.5, 0.6));
            $item(['name' => "$mat Tower Shield", 'rarity' => 2, 'slot' => Slot::Shield->value, 'level_req' => $lq] + $s(2, 0.5, 1.1, 1.2));
            $item(['name' => "Fine $mat Hauberk", 'rarity' => 2, 'slot' => Slot::Armour->value, 'level_req' => $lq] + $a(2));
            // Rare
            $item(['name' => "Masterwork $mat Blade", 'rarity' => 3, 'slot' => Slot::Weapon->value, 'level_req' => $lq] + $w(3));
            $item(['name' => "Masterwork $mat Greataxe", 'rarity' => 3, 'slot' => Slot::Weapon->value, 'level_req' => $lq] + $w(3, 1.3, 0.4, 0.5));
            $item(['name' => "Masterwork $mat Aegis", 'rarity' => 3, 'slot' => Slot::Shield->value, 'level_req' => $lq] + $s(3));
            $item(['name' => "Masterwork $mat Plate", 'rarity' => 3, 'slot' => Slot::Armour->value, 'level_req' => $lq] + $a(3));
            // Epic
            $item(['name' => $epic[0], 'rarity' => 4, 'slot' => Slot::Weapon->value, 'level_req' => $lq] + $w(4));
            $item(['name' => $epic[1], 'rarity' => 4, 'slot' => Slot::Shield->value, 'level_req' => $lq] + $s(4));
            $item(['name' => $epic[2], 'rarity' => 4, 'slot' => Slot::Armour->value, 'level_req' => $lq] + $a(4));
            // Legendary
            $item(['name' => $legendary[0], 'rarity' => 5, 'slot' => Slot::Weapon->value, 'level_req' => $lq, 'description' => 'A weapon with a story.'] + $w(5));
            $item(['name' => $legendary[1], 'rarity' => 5, 'slot' => Slot::Shield->value, 'level_req' => $lq, 'description' => 'Has turned aside more than blades.'] + $s(5));
            $item(['name' => $legendary[2], 'rarity' => 5, 'slot' => Slot::Armour->value, 'level_req' => $lq, 'description' => 'Worn by someone who did not die easily.'] + $a(5));
        }

        // Mythic gear: one set per zone band from level 30, droppable only from mythic creatures.
        foreach ([
            [30, 'Pale Monarch\'s Crown Blade', 'Monarch\'s Last Wall', 'Vestment of the Pale Court'],
            [50, 'Eternal Pharaoh\'s Khopesh', 'Shield of the Eternal Sun', 'Raiment of the Undying'],
            [75, 'Firstborn Flame', 'Cinder Heart Bulwark', 'Armour of the First Fire'],
            [100, 'Last Archangel\'s Spear', 'Halo of the Fallen', 'Plate of the Final Dawn'],
            [120, 'Unmaking', 'The Null Gate', 'Shell of the Unmade'],
        ] as [$lvl, $wn, $sn, $an]) {
            $item(['name' => $wn, 'rarity' => 6, 'slot' => Slot::Weapon->value, 'level_req' => $lvl, 'description' => 'Only the rarest creatures carry this.'] + $gearStats(Slot::Weapon->value, $lvl, 6));
            $item(['name' => $sn, 'rarity' => 6, 'slot' => Slot::Shield->value, 'level_req' => $lvl, 'description' => 'Only the rarest creatures carry this.'] + $gearStats(Slot::Shield->value, $lvl, 6));
            $item(['name' => $an, 'rarity' => 6, 'slot' => Slot::Armour->value, 'level_req' => $lvl, 'description' => 'Only the rarest creatures carry this.'] + $gearStats(Slot::Armour->value, $lvl, 6));
        }

        // ===========================================================================
        // Pets found in the wild (levelled, stats scale with level)
        // ===========================================================================
        $petStats = function (int $level, int $rarity, float $mult = 1.0) use ($rarityMult, $petPerLevel): array {
            $m = $rarityMult[$rarity] * $mult;
            $L = max(1, $level);
            return ['atk' => (int)round($L * $petPerLevel['atk'] * $m), 'def' => (int)round($L * $petPerLevel['def'] * $m), 'hp' => (int)round($L * $petPerLevel['hp'] * $m)];
        };
        $wildPets = [
            // name, level, rarity, effects, description
            // Thorns: reflect a share of each blow taken, before your defence.
            ['Bramble Hedgehog', 9, 2, ['thorns_pct' => 5], 'Rolls into a ball, pointy side out.'],
            ['Quillback Porcupine', 28, 3, ['thorns_pct' => 8], 'Nobody pets it twice.'],
            ['Thornback Drake', 70, 5, ['thorns_pct' => 14, 'crit_pct' => 4], 'Its scales end in hooks.'],
            ['Stray Dog', 1, 1, [], 'Loyal, hungry, yours.'],
            ['Field Mouse', 2, 1, [], 'Fits in a pocket.'],
            ['Barn Cat', 3, 1, [], 'Tolerates you.'],
            ['Mule', 8, 1, [], 'Carries a surprising amount.'],
            ['Hound', 12, 1, [], 'Good nose.'],
            ['Falcon', 18, 1, [], 'Sees further than you do.'],
            ['Hunting Hawk', 25, 1, [], 'Dives fast.'],
            ['Boar Piglet', 30, 1, [], 'It will grow.'],
            ['Mountain Goat', 40, 1, [], 'Sure-footed and stubborn.'],
            ['Snow Hare', 52, 1, [], 'Invisible on the tundra.'],
            ['Ember Newt', 64, 1, [], 'Warm to the touch.'],
            ['Shade Cat', 77, 1, [], 'Mostly shadow.'],
            ['Star Moth', 90, 1, [], 'Drawn to anything that glows.'],
            ['Void Mite', 105, 1, [], 'Should not exist. Does.'],

            ['Fox Kit', 4, 2, ['silver_pct' => 2], 'Finds coins in the grass.'],
            ['Raven', 9, 2, ['xp_pct' => 1], 'Remembers everything.'],
            ['Marsh Toad', 14, 2, ['dodge_pct' => 1], 'Slippery.'],
            ['Crypt Bat', 20, 2, ['lifesteal_pct' => 1], 'Thirsty.'],
            ['Mine Mole', 28, 2, ['loot_pct' => 3], 'Digs things up.'],
            ['Sand Fennec', 42, 2, ['silver_pct' => 4], 'Big ears, bigger appetite.'],
            ['Frost Owl', 54, 2, ['xp_pct' => 1], 'Watches, learns.'],
            ['Lava Gecko', 66, 2, ['crit_pct' => 3], 'Bites hot.'],
            ['Shadow Hare', 79, 2, ['dodge_pct' => 3], 'Gone before you blink.'],
            ['Comet Finch', 92, 2, ['xp_pct' => 2], 'Sings in starlight.'],
            ['Rift Mouse', 107, 2, ['loot_pct' => 5], 'Steals from other worlds.'],

            ['Wolf Pup', 6, 3, ['crit_pct' => 3], 'Will be a wolf one day.'],
            ['Bog Hatchling', 15, 3, ['lifesteal_pct' => 2, 'dodge_pct' => 2], 'Two heads already.'],
            ['Bone Hound', 22, 3, ['crit_pct' => 4, 'pillage_pct' => 2], 'Does not need feeding.'],
            ['Rock Beetle', 31, 3, ['pvp_def_pct' => 6], 'Armoured and patient.'],
            ['Scorpion Pup', 45, 3, ['crit_pct' => 5, 'lifesteal_pct' => 2], 'The sting grows with it.'],
            ['Ice Lynx', 56, 3, ['dodge_pct' => 4, 'crit_pct' => 3], 'Silent on snow.'],
            ['Cinder Fox', 68, 3, ['silver_pct' => 8, 'crit_pct' => 3], 'Its tail is on fire. It is fine.'],
            ['Nightmare Foal', 81, 3, ['pillage_pct' => 5, 'crit_pct' => 4], 'Hooves that smoke.'],
            ['Astral Jellyfish', 94, 3, ['xp_pct' => 3, 'dodge_pct' => 3], 'Drifts through walls.'],
            ['Entropy Imp', 110, 3, ['crit_pct' => 6, 'loot_pct' => 6], 'Laughs at order.'],

            ['Hydra Hatchling', 16, 4, ['lifesteal_pct' => 4, 'crit_pct' => 4], 'Cut one head off, it grows two.'],
            ['Lich\'s Familiar', 26, 4, ['xp_pct' => 3, 'lifesteal_pct' => 3], 'Whispers forbidden shortcuts.'],
            ['Basilisk Hatchling', 36, 4, ['pvp_def_pct' => 10, 'crit_pct' => 4], 'Do not meet its gaze.'],
            ['Sand Wyrmling', 48, 4, ['silver_pct' => 10, 'loot_pct' => 5], 'Hoards instinctively.'],
            ['Wyvern Chick', 60, 4, ['crit_pct' => 8, 'dodge_pct' => 4], 'Already has a sting.'],
            ['Drakeling', 72, 4, ['crit_pct' => 7, 'lifesteal_pct' => 4], 'Breathes small, hot fires.'],
            ['Void Hound Pup', 86, 4, ['dodge_pct' => 6, 'pillage_pct' => 6], 'Hunts between moments.'],
            ['Star Golem Core', 100, 4, ['pvp_def_pct' => 12, 'hp_regen_pct' => 2], 'A heart of compressed starlight.'],
            ['Chrono Cub', 115, 4, ['xp_pct' => 4, 'energy_regen' => 1], 'Ages backwards on Tuesdays.'],

            ['Greenwood Treant Sapling', 10, 5, ['hp_regen_pct' => 3, 'loot_pct' => 8], 'Roots itself wherever you rest.'],
            ['Hydra Matriarch\'s Egg', 20, 5, ['lifesteal_pct' => 8, 'crit_pct' => 5], 'Something inside is counting.'],
            ['Pale Monarch\'s Raven', 30, 5, ['xp_pct' => 4, 'silver_pct' => 8], 'It served a king once.'],
            ['Mountain Heart Golem', 42, 5, ['pvp_def_pct' => 18, 'hp_regen_pct' => 3], 'Slow, immovable, loyal.'],
            ['Pharaoh\'s Jackal', 55, 5, ['silver_pct' => 15, 'pillage_pct' => 8], 'Guards tombs. Robs them too.'],
            ['Winter Fawn', 68, 5, ['dodge_pct' => 8, 'energy_regen' => 1], 'Snow falls wherever it walks.'],
            ['Phoenix Hatchling', 80, 5, ['hp_regen_pct' => 5, 'lifesteal_pct' => 6], 'Warm. Always warm.'],
            ['Hollow God\'s Eye', 92, 5, ['crit_pct' => 12, 'dodge_pct' => 6], 'It sees you. It likes you.'],
            ['Archangel\'s Dove', 104, 5, ['xp_pct' => 5, 'hp_regen_pct' => 4], 'A last gift from a fallen host.'],
            ['Paradox Kitten', 118, 5, ['loot_pct' => 12, 'crate_pct' => 20, 'crit_pct' => 6], 'Both asleep and awake.'],
        ];
        foreach ($wildPets as [$name, $lvl, $rarity, $fx, $desc]) {
            $item(['name' => $name, 'rarity' => $rarity, 'slot' => Slot::Pet->value, 'level_req' => $lvl, 'effects' => $fx, 'description' => $desc, 'source' => 'drop'] + $petStats($lvl, $rarity));
        }

        // ===========================================================================
        // Crate pets: level 1, modest stats, effects that scale with you
        // ===========================================================================
        $cratePets = [
            // name, rarity, tier, stats [atk, def, hp], effects, description
            ['Alley Kitten', 2, 1, [1, 1, 8], ['silver_pct' => 3], 'Found you first.'],
            ['Lost Puppy', 2, 1, [1, 1, 10], ['loot_pct' => 3], 'Brings you things.'],
            ['Pocket Hedgehog', 2, 1, [0, 2, 8], ['pvp_def_pct' => 3], 'Prickly in your defence.'],
            ['Garden Toad', 2, 1, [1, 1, 10], ['dodge_pct' => 1], 'Hops out of the way.'],
            ['Dusty Owlet', 2, 1, [1, 1, 8], ['xp_pct' => 1], 'Wise beyond its fluff.'],
            ['Clockwork Mouse', 3, 1, [2, 2, 15], ['energy_regen' => 1], 'Ticks when it is pleased.'],
            ['Emerald Snake', 3, 1, [3, 1, 15], ['lifesteal_pct' => 3], 'Its bite heals you.'],
            ['Marsh Drake Hatchling', 3, 1, [3, 2, 15], ['crit_pct' => 5], 'Snaps at anything.'],
            ['Silver Fox Kit', 3, 2, [2, 2, 15], ['silver_pct' => 8], 'Smells coins.'],
            ['Thunder Hawk', 4, 1, [4, 2, 25], ['crit_pct' => 9], 'Strikes like weather.'],
            ['Gloom Panther Cub', 4, 2, [3, 3, 25], ['dodge_pct' => 6], 'A shadow with teeth.'],
            ['Golden Scarab Beetle', 4, 2, [2, 4, 25], ['silver_pct' => 12, 'loot_pct' => 5], 'Lucky and shiny.'],
            ['Mana Sprite', 4, 3, [3, 3, 25], ['energy_regen' => 1, 'xp_pct' => 3], 'Fizzes with stolen magic.'],
            ['Sunfire Fox', 5, 1, [5, 5, 40], ['silver_pct' => 15, 'xp_pct' => 4, 'crit_pct' => 5], 'Nine tails, each a small sunrise.'],
            ['Stormwing Griffin', 5, 2, [7, 5, 40], ['crit_pct' => 12, 'dodge_pct' => 6], 'Owns the sky it flies in.'],
            ['Deepwater Kraken Spawn', 5, 2, [5, 6, 60], ['lifesteal_pct' => 10, 'pvp_def_pct' => 8], 'Eight small arms, one big appetite.'],
            ['Frostfang Direwolf', 5, 3, [7, 7, 50], ['pvp_def_pct' => 15, 'crit_pct' => 8, 'pillage_pct' => 5], 'Leads the pack. You are the pack.'],
            ['Phoenix Chick', 5, 3, [5, 5, 60], ['hp_regen_pct' => 5, 'lifesteal_pct' => 5], 'Dies occasionally. Gets over it.'],
            ['Celestial Unicorn', 5, 4, [6, 6, 50], ['xp_pct' => 7, 'loot_pct' => 10, 'energy_regen' => 1], 'Only Gilded Caches hold one.'],
            ['Ember Dragon Whelp', 6, 1, [10, 8, 80], ['crit_pct' => 15, 'silver_pct' => 15, 'lifesteal_pct' => 5], 'The rarest thing in a Hunter\'s Cache.'],
            ['Void Panther', 6, 2, [10, 10, 80], ['dodge_pct' => 12, 'crit_pct' => 12, 'pillage_pct' => 10], 'It was never really there.'],
            ['Astral Leviathan Calf', 6, 3, [8, 12, 100], ['xp_pct' => 9, 'loot_pct' => 15, 'energy_regen' => 2], 'Swims through the night sky.'],
            ['The First Phoenix', 6, 4, [10, 10, 120], ['hp_regen_pct' => 8, 'lifesteal_pct' => 10, 'crit_pct' => 10, 'xp_pct' => 5], 'Every other phoenix is its echo.'],
        ];
        foreach ($cratePets as [$name, $rarity, $tier, $st, $fx, $desc]) {
            $item(['name' => $name, 'rarity' => $rarity, 'slot' => Slot::Pet->value, 'level_req' => 1, 'atk' => $st[0], 'def' => $st[1], 'hp' => $st[2], 'effects' => $fx, 'description' => $desc, 'source' => 'crate', 'crate_tier' => $tier]);
        }

        // ===========================================================================
        // Trinkets found in the wild
        // ===========================================================================
        $wildTrinkets = [
            ['Bramble Charm', 6, 1, ['thorns_pct' => 4], 'A twist of briar that bites back.'],
            ['Hedge Knight\'s Spur', 18, 2, ['thorns_pct' => 6], 'Worn on the wrong end.'],
            ['Thornmail Clasp', 32, 3, ['thorns_pct' => 9], 'Holds a cloak of nails together.'],
            ['Briar Crown', 58, 4, ['thorns_pct' => 12, 'pvp_def_pct' => 6], 'Heavy is the head. Heavier the hand that strikes it.'],
            ['Heart of the Bramble', 95, 5, ['thorns_pct' => 16, 'lifesteal_pct' => 3], 'Beats with sap and spite.'],
            ['Lucky Rabbit\'s Foot', 1, 1, ['loot_pct' => 2], 'Not lucky for the rabbit.'],
            ['Copper Ring', 3, 1, ['silver_pct' => 3], 'Turns your finger green.'],
            ['Wooden Charm', 5, 1, [], 'Carved by someone who cared.', [0, 0, 10]],
            ['Traveller\'s Compass', 8, 1, ['xp_pct' => 1], 'Points roughly north.'],
            ['Tin Whistle', 12, 1, ['crit_pct' => 2], 'Startles the enemy.'],
            ['Bone Dice', 18, 1, ['silver_pct' => 4], 'Loaded, probably.'],
            ['Iron Band', 25, 1, [], 'Heavy and reassuring.', [0, 6, 20]],
            ['Sand Glass', 40, 1, ['xp_pct' => 1], 'Time runs out faster than it should.'],
            ['Frost Bead', 55, 1, ['dodge_pct' => 2], 'Cold enough to sting.'],
            ['Ash Token', 70, 1, ['crit_pct' => 3], 'Still warm.'],
            ['Shade Coin', 85, 1, ['silver_pct' => 6], 'Minted nowhere.'],
            ['Star Shard', 100, 1, ['xp_pct' => 2], 'A piece of the sky.'],

            ['Hunter\'s Talisman', 6, 2, ['loot_pct' => 4], 'Prey comes easier.'],
            ['Miser\'s Purse', 10, 2, ['silver_pct' => 6], 'Never quite empty.'],
            ['Scholar\'s Lens', 14, 2, ['xp_pct' => 2], 'Everything is a lesson.'],
            ['Brawler\'s Knuckle', 20, 2, ['crit_pct' => 4], 'Dented.'],
            ['Wanderer\'s Boots Charm', 24, 2, ['hunt_energy' => 1], 'Lighter steps.'],
            ['Gambler\'s Coin', 35, 2, ['crate_pct' => 10], 'Heads, you find a crate.'],
            ['Duellist\'s Favour', 45, 2, ['pvp_def_pct' => 8], 'A ribbon from an admirer.'],
            ['Rimeheart', 60, 2, ['dodge_pct' => 4], 'Beats slowly.'],
            ['Emberstone', 72, 2, ['crit_pct' => 6], 'Glows when you are angry.'],
            ['Nightglass', 88, 2, ['lifesteal_pct' => 3], 'Shows your reflection, hungry.'],
            ['Cometdust Vial', 100, 2, ['xp_pct' => 3], 'Sparkles if shaken.'],

            ['Thief\'s Mark', 15, 3, ['pillage_pct' => 5, 'silver_pct' => 5], 'A brand the guild knows.'],
            ['Warden\'s Seal', 22, 3, ['pvp_def_pct' => 12], 'Holds the line.'],
            ['Lucky Horseshoe', 30, 3, ['loot_pct' => 8, 'crate_pct' => 10], 'Hung the right way up.'],
            ['Bloodstone Ring', 38, 3, ['lifesteal_pct' => 5], 'Pulses in combat.'],
            ['Sage\'s Hourglass', 50, 3, ['xp_pct' => 4], 'Sand that falls upward.'],
            ['Golden Scarab', 62, 3, ['silver_pct' => 12], 'Rolls riches toward you.'],
            ['Wyvern Fang', 75, 3, ['crit_pct' => 8], 'Still venomous.'],
            ['Voidglass Eye', 90, 3, ['dodge_pct' => 6, 'crit_pct' => 4], 'Sees the blow before it lands.'],
            ['Astral Compass', 105, 3, ['hunt_energy' => 1, 'xp_pct' => 3], 'Points at whatever you need most.'],

            ['Hunter\'s Heart', 25, 4, ['loot_pct' => 12, 'crate_pct' => 15], 'Taken from a legend.'],
            ['Dragon\'s Avarice', 45, 4, ['silver_pct' => 18], 'Everything is yours by right.'],
            ['Chronomancer\'s Watch', 65, 4, ['xp_pct' => 5, 'energy_regen' => 1], 'Runs a little ahead.'],
            ['Berserker\'s Idol', 85, 4, ['crit_pct' => 12, 'lifesteal_pct' => 6], 'Hungers with you.'],
            ['Mirror of Shadows', 105, 4, ['dodge_pct' => 10, 'pvp_def_pct' => 15], 'Attacks land on your reflection.'],
        ];
        foreach ($wildTrinkets as $t) {
            [$name, $lvl, $rarity, $fx, $desc] = $t;
            $st = $t[5] ?? [0, 0, 0];
            $item(['name' => $name, 'rarity' => $rarity, 'slot' => Slot::Trinket->value, 'level_req' => $lvl, 'atk' => $st[0], 'def' => $st[1], 'hp' => $st[2], 'effects' => $fx, 'description' => $desc, 'source' => 'drop']);
        }

        // ===========================================================================
        // Crate trinkets: level 1, pure effects
        // ===========================================================================
        $crateTrinkets = [
            ['Tarnished Locket', 2, 1, ['silver_pct' => 4], 'Someone\'s face inside, worn smooth.'],
            ['Faded Map', 2, 1, ['xp_pct' => 1], 'Mostly accurate.'],
            ['Rusty Lockpick', 2, 1, ['loot_pct' => 3], 'Opens what it should not.'],
            ['Chipped Die', 2, 1, ['crate_pct' => 6], 'Lands on six more than it should.'],
            ['Brass Knuckles', 2, 1, ['crit_pct' => 2], 'Unsporting.'],
            ['Cracked Mirror', 2, 1, ['dodge_pct' => 1], 'Seven years of something.'],
            ['Hunter\'s Mark', 3, 1, ['loot_pct' => 6, 'crate_pct' => 8], 'The wilds give you more.'],
            ['Coinpurse of Plenty', 3, 1, ['silver_pct' => 8], 'Jingles when nobody is near.'],
            ['Tome of Insight', 3, 1, ['xp_pct' => 2], 'Rewrites itself nightly.'],
            ['Blood Vial', 3, 1, ['lifesteal_pct' => 3], 'Do not ask whose.'],
            ['Shadow Cloak Pin', 3, 2, ['dodge_pct' => 3], 'Fastens the dark around you.'],
            ['Warhorn Pendant', 3, 2, ['crit_pct' => 5], 'Hear it and strike true.'],
            ['Phantom\'s Veil', 4, 1, ['dodge_pct' => 6, 'pvp_def_pct' => 10], 'Half of you is elsewhere.'],
            ['Greedy Idol', 4, 1, ['silver_pct' => 15], 'It wants. You get.'],
            ['Mentor\'s Hourglass', 4, 2, ['xp_pct' => 4], 'Every fight teaches twice.'],
            ['Lucky Totem', 4, 2, ['loot_pct' => 10, 'crate_pct' => 15], 'Carved from a jackpot.'],
            ['Vampire\'s Fang', 4, 3, ['lifesteal_pct' => 8], 'Keeps you standing.'],
            ['Assassin\'s Edge', 4, 3, ['crit_pct' => 10], 'Finds the gap.'],
            ['Heart of the Greenwood', 5, 1, ['loot_pct' => 15, 'crate_pct' => 25, 'xp_pct' => 3], 'The forest provides. Generously.'],
            ['Midas Signet', 5, 2, ['silver_pct' => 30, 'pillage_pct' => 8], 'Everything you touch, eventually.'],
            ['Eye of the Storm', 5, 2, ['crit_pct' => 15, 'dodge_pct' => 8], 'Calm at the centre of violence.'],
            ['Chronoshard', 5, 3, ['xp_pct' => 9, 'energy_regen' => 2], 'A second of forever.'],
            ['Soulreaper Pendant', 5, 3, ['lifesteal_pct' => 12, 'crit_pct' => 8], 'Every blow feeds you.'],
            ['Crown of Avarice', 5, 4, ['silver_pct' => 25, 'loot_pct' => 12, 'crate_pct' => 20, 'pillage_pct' => 10], 'Gilded Cache exclusive. Wear your greed.'],
            ['Shard of the Unmade', 6, 1, ['crit_pct' => 20, 'dodge_pct' => 10, 'lifesteal_pct' => 5], 'A splinter of the thing at the end of the world.'],
            ['Dragonheart', 6, 2, ['silver_pct' => 25, 'xp_pct' => 7, 'loot_pct' => 15], 'Still beating. Still greedy.'],
            ['Tear of the Void', 6, 3, ['energy_regen' => 3, 'hunt_energy' => 2, 'xp_pct' => 5], 'Weightless. Tireless.'],
            ['The Worldseed', 6, 4, ['loot_pct' => 20, 'crate_pct' => 30, 'silver_pct' => 20, 'xp_pct' => 7, 'crit_pct' => 10], 'Plant it and a new world grows. Keep it and this one bends to you.'],
        ];
        foreach ($crateTrinkets as [$name, $rarity, $tier, $fx, $desc]) {
            $item(['name' => $name, 'rarity' => $rarity, 'slot' => Slot::Trinket->value, 'level_req' => 1, 'effects' => $fx, 'description' => $desc, 'source' => 'crate', 'crate_tier' => $tier]);
        }

        // ===========================================================================
        // Enemies by zone. Format: name, level, rarity.
        // ===========================================================================
        $zones = [
            'Greenwood Fringe' => [
                ['Wild Boar', 3, 1], ['Giant Spider', 4, 1], ['Bandit Scout', 5, 1], ['Grey Wolf', 6, 1], ['Poacher', 7, 1], ['Mud Crab', 2, 1], ['Hedge Sprite', 1, 1],
                ['Hollow Stump Sprite', 5, 2], ['Wolf Pack Leader', 7, 2], ['Giant Hornet Queen', 3, 2],
                ['Goblin Shaman', 7, 3], ['Bandit Captain', 8, 3],
                ['Boar King', 8, 4],
                ['Old Greenwood Treant', 8, 5],
                ['Shadow of the Greenwood', 8, 6],
            ],
            'Thornmarsh' => [
                ['Marsh Leech', 9, 1], ['Crocodile', 10, 1], ['Bog Zombie', 11, 1], ['Mire Troll', 12, 1], ['Swamp Rat Swarm', 13, 1], ['Reed Stalker', 14, 1], ['Marsh Harpy', 15, 1],
                ['Will-o-Wisp', 13, 2], ['Giant Toad', 10, 2], ['Marsh Witch\'s Puppet', 16, 2],
                ['Bog Witch', 11, 3], ['Drowned Knight', 14, 3],
                ['Hag Coven Mother', 15, 4],
                ['Thornmarsh Hydra', 16, 5],
                ['Mother of Leeches', 16, 6],
            ],
            'Ashen Catacombs' => [
                ['Skeleton Archer', 17, 1], ['Ghoul', 18, 1], ['Plague Rat Swarm', 19, 1], ['Grave Robber', 20, 1], ['Restless Dead', 21, 1], ['Catacomb Spider', 22, 1], ['Tomb Guard', 25, 1],
                ['Grave Wight', 20, 2], ['Headless Knight', 23, 2], ['Cursed Monk', 24, 2],
                ['Necromancer Acolyte', 21, 3], ['Crypt Stalker', 24, 3],
                ['Bone Golem', 23, 4], ['Lich Apprentice', 25, 4],
                ['Skeleton King', 26, 5],
                ['The Pale Monarch', 26, 6],
            ],
            'Ironpeak Mines' => [
                ['Kobold Miner', 27, 1], ['Cave Troll', 29, 1], ['Dwarven Deserter', 30, 1], ['Tunnel Spider', 31, 1], ['Molten Salamander', 36, 1], ['Rockfall Elemental', 33, 1], ['Mine Overseer', 37, 1],
                ['Rock Wyrm', 32, 2], ['Deep Bat Colony', 28, 2], ['Gem Mimic', 35, 2],
                ['Deep Gnome Saboteur', 33, 3], ['Basilisk', 34, 3],
                ['Iron Golem', 35, 4], ['Kobold King', 37, 4],
                ['Ironpeak Behemoth', 38, 5],
                ['Heart of the Mountain', 38, 6],
            ],
            'Sunscorch Dunes' => [
                ['Sand Scorpion', 39, 1], ['Dune Raider', 40, 1], ['Scarab Swarm', 41, 1], ['Sun-blind Hyena', 43, 1], ['Mirage Stalker', 45, 1], ['Tomb Bandit', 47, 1], ['Dust Devil', 49, 1],
                ['Mummified Priest', 42, 2], ['Giant Sand Spider', 44, 2], ['Caravan Deserter', 46, 2],
                ['Sand Wyrm', 44, 3], ['Scorch Elemental', 47, 3],
                ['Djinn of Embers', 46, 4], ['Dune Colossus', 50, 4],
                ['Sphinx', 48, 5],
                ['Eternal Pharaoh', 50, 6],
            ],
            'Frostfang Reaches' => [
                ['Frost Wolf', 51, 1], ['Snow Harpy', 52, 1], ['Ice Troll', 53, 1], ['Frozen Bandit', 54, 1], ['Tundra Mammoth', 57, 1], ['Blizzard Wraith', 60, 1], ['Rime Bear', 62, 1],
                ['Yeti', 55, 2], ['Aurora Spirit', 59, 2], ['Ice Mephit Swarm', 58, 2],
                ['Frozen Revenant', 56, 3], ['Glacial Wyvern', 61, 3],
                ['Rime Witch', 58, 4], ['Ice Giant Reaver', 62, 4],
                ['Frost Giant', 60, 5],
                ['Winter Itself', 62, 6],
            ],
            'Emberfall Volcano' => [
                ['Magma Hound', 63, 1], ['Fire Imp Pack', 64, 1], ['Lava Serpent', 67, 1], ['Ash Ghoul', 69, 1], ['Basalt Crawler', 70, 1], ['Cinder Bat Swarm', 73, 1], ['Smoke Stalker', 74, 1],
                ['Obsidian Golem', 66, 2], ['Pyre Cultist', 65, 2], ['Magma Elemental', 71, 2],
                ['Cinder Drake', 68, 3], ['Ash Wraith', 71, 3],
                ['Flame Djinn', 70, 4], ['Volcanic Titan', 75, 4],
                ['Ember Phoenix', 72, 5],
                ['Firstborn Flame', 75, 6],
            ],
            'Shadowfen Abyss' => [
                ['Shade Stalker', 76, 1], ['Void Hound', 78, 1], ['Tenebrous Serpent', 79, 1], ['Gloom Cultist', 81, 1], ['Pit Lurker', 83, 1], ['Nether Bat Swarm', 85, 1], ['Oblivion Ghoul', 87, 1],
                ['Abyssal Cultist', 80, 2], ['Whispering Shade', 84, 2], ['Voidspawn', 87, 2],
                ['Nightmare Steed', 82, 3], ['Dread Knight', 85, 3],
                ['Eldritch Horror', 84, 4], ['Shadow Dragon', 86, 4],
                ['Abyssal Warden', 88, 5],
                ['The Hollow God', 88, 6],
            ],
            'Celestial Spire' => [
                ['Fallen Seraph', 89, 1], ['Star Golem', 91, 1], ['Spire Sentinel', 92, 1], ['Nebula Wisp', 98, 1], ['Sky Serpent', 94, 1], ['Astral Hound', 97, 1], ['Starfall Knight', 101, 1],
                ['Astral Jelly', 90, 2], ['Choir of Light', 95, 2], ['Comet Wraith', 99, 2],
                ['Comet Hawk', 93, 3], ['Voidsworn Paladin', 95, 3],
                ['Celestial Guardian', 96, 4], ['Star Leviathan', 102, 4],
                ['Archon of Dawn', 100, 5],
                ['Last Archangel', 102, 6],
            ],
            'The Howling Void' => [
                ['Void Reaver', 103, 1], ['Rift Stalker', 105, 1], ['Entropy Beast', 106, 1], ['Unlight Horror', 109, 1], ['Hollow Titan', 113, 1], ['Null Serpent', 115, 1], ['Echo of Nothing', 119, 1],
                ['Chrono Wraith', 108, 2], ['Paradox Swarm', 110, 2], ['Static Colossus', 117, 2],
                ['Null Titan', 111, 3], ['Paradox Knight', 116, 3],
                ['Worldeater Spawn', 114, 4], ['Singularity Serpent', 112, 4],
                ['Herald of Endings', 118, 5],
                ['The Unmade', 120, 6],
            ],
        ];
        foreach ($zones as $zone => $list) {
            foreach ($list as [$name, $lvl, $rarity]) {
                $enemy($name, $lvl, $rarity, $zone);
            }
        }

        // Raid bosses: never found while hunting.
        foreach ([
            ['Grimwald the Ogre Champion', 15, 'Thornmarsh'],
            ['Hydra Matriarch', 30, 'Thornmarsh'],
            ['Behemoth Prime', 45, 'Ironpeak Mines'],
            ['Pharaoh Akhen-Ra', 60, 'Sunscorch Dunes'],
            ['Ymirsson, Frost Titan', 75, 'Frostfang Reaches'],
            ['Pyroclast, the Living Volcano', 90, 'Emberfall Volcano'],
            ['The Hollow God Awakened', 105, 'Shadowfen Abyss'],
            ['Voidmother', 120, 'The Howling Void'],
        ] as [$name, $lvl, $zone]) {
            $enemy($name, $lvl, 6, $zone, true, 50 * $lvl);
        }

        // ===========================================================================
        // Raids by tier (config game.raids.tiers): bosses fought in turn, never
        // found while hunting or as the world boss, and gear found nowhere else.
        // Skipped until the migration that adds raid_tier has run.
        // ===========================================================================
        if (Schema::hasColumn('enemies', 'raid_tier')) {
            $raidTiers = [
                // tier => [bosses, weakest first; the last is fought only in the weekly raid], [epic pet name, pet effects],
                //         the raid legendary [name, slot, effects], weekly legendaries [weapon, shield, armour, trinket]
                1 => [
                    ['Snagtooth the Goblin Warchief', 'Old Mother Bramble', 'Gorvak the Bridge Troll', 'The Barrow King', 'Fenrisa, Wolf of the Long Night'],
                    ['Barrowdeep Ghosthound', ['loot_pct' => 6]],
                    ["Barrow King's Crown-Splitter", Slot::Weapon->value, ['crit_pct' => 6]],
                    ['Fang of the Long Night', 'Moonhowl Ward', 'Pelt of Fenrisa', 'Eye of the Hunting Moon'],
                ],
                2 => [
                    ['Captain Rotgut', 'Morwenna the Bog Witch', 'Ironjaw the Siege Ogre', 'Skarvold the Wyrm-Rider', 'The Lantern Wraith', 'Queen Ixathra of the Hive', 'Malgrith, the Bone Colossus'],
                    ['Drowned Keep Eel', ['lifesteal_pct' => 3]],
                    ['Tide of the Drowned Captain', Slot::Weapon->value, ['lifesteal_pct' => 5, 'crit_pct' => 4]],
                    ["Malgrith's Spinebreaker", "Hive-Queen's Carapace", 'Bone Colossus Plate', 'Lantern of Lost Souls'],
                ],
                3 => [
                    ['Sandreaver Khet', 'The Glass Golem', 'Saint Varro the Fallen', 'Dusk, the Nightmare Stallion', 'The Many-Eyed Warden', 'Thornqueen Sylvaine', 'Archmage Corvin the Unbound', 'Ashkara, the Burning Sphinx'],
                    ['Glass Sepulchre Scarab', ['dodge_pct' => 4]],
                    ["Sphinx's Final Riddle", Slot::Shield->value, ['dodge_pct' => 6, 'thorns_pct' => 8]],
                    ["Ashkara's Burning Claw", 'Mirror of the Glass Golem', 'Raiment of the Burning Sphinx', "Corvin's Unbound Grimoire"],
                ],
                4 => [
                    ['Grendlemaw', 'The Clockwork Tyrant', 'Vesh, Lord of Leeches', 'The Weeping Titan', 'Harrowgast the Plague Knight', 'Stormcaller Ulvra', 'The Abyssal Choir', 'Kraggoth the Mountain-Eater', 'Seraphine of the Black Wings', 'Nidhogg, Root-Gnawer'],
                    ['Titanfall Gryphon', ['crit_pct' => 5]],
                    ['Titanheart Maul', Slot::Weapon->value, ['crit_pct' => 8, 'lifesteal_pct' => 5]],
                    ['Root of Nidhogg', 'Black-Wing Bastion', "Kraggoth's Mountain Hide", 'Choirstone of the Abyss'],
                ],
                5 => [
                    ['The Starving Star', 'Lady Mournveil', 'The Oblivion Engine', 'The Last Paladin', 'Thal-Zuun the Dreaming', 'Chronarch Vel', 'The Twin Kings of Ash', 'Morrowmaw', 'The Eclipse Hydra', 'The Unwritten', 'Aeonfather', 'Zenith, the God Who Fell'],
                    ['Fallen Star Wisp', ['xp_pct' => 4]],
                    ["Fallen Star's Edge", Slot::Weapon->value, ['crit_pct' => 10, 'lifesteal_pct' => 6]],
                    ['Zenith, Godslayer', 'Shield of the Fallen Sky', 'Godplate of the Fallen Star', 'Heart of Zenith'],
                ],
            ];
            // The ten raid Epics of each tier: [suffix, slot, attack/defence/health tilts]; pet and trinkets get effects.
            $epicPieces = [
                ['Reaver', Slot::Weapon->value, [1.2, 0.6, 0.7]],
                ['Longsword', Slot::Weapon->value, [1, 1, 1]],
                ['Warpike', Slot::Weapon->value, [1, 1.4, 0.8]],
                ['Bulwark', Slot::Shield->value, [0.5, 1.1, 1.2]],
                ['Aegis', Slot::Shield->value, [1, 1, 1]],
                ['Warplate', Slot::Armour->value, [0.5, 1.15, 1.2]],
                ['Hauberk', Slot::Armour->value, [1, 1, 1]],
            ];
            foreach ($raidTiers as $t => [$bosses, $pet, $legendary, $weekly]) {
                $cfg = config("game.raids.tiers.$t");
                $raid = $cfg['name'];
                $short = preg_replace('/^The /', '', $raid);
                // Bosses from a quarter into the tier to its top; the weekly's last boss a little beyond.
                $n = count($bosses);
                foreach ($bosses as $i => $name) {
                    $lvl = $i === $n - 1 ? min(155, $cfg['max'] + 5)
                        : (int) round($cfg['min'] + ($cfg['max'] - $cfg['min']) * (0.25 + 0.75 * $i / max(1, $n - 2)));
                    Enemy::updateOrCreate(['name' => $name], Balance::enemyStats($lvl, 6, true) + [
                        'level' => $lvl, 'rarity' => 6, 'zone' => $raid, 'is_boss' => true, 'raid_tier' => $t, 'bonus_xp' => 50 * $lvl,
                    ]);
                    $this->enemies++;
                }
                // Gear sized a third of the way into the tier, wearable from its first level.
                $lq = $cfg['min'];
                $lvl = (int) round($cfg['min'] + ($cfg['max'] - $cfg['min']) / 3);
                $from = "Found only in $raid.";
                foreach ($epicPieces as [$suffix, $slot, [$at, $dt, $ht]]) {
                    $item(['name' => "$short $suffix", 'rarity' => 4, 'slot' => $slot, 'level_req' => $lq, 'description' => $from, 'source' => 'raid', 'raid_tier' => $t] + $gearStats($slot, $lvl, 4, $at, $dt, $ht));
                }
                $item(['name' => $pet[0], 'rarity' => 4, 'slot' => Slot::Pet->value, 'level_req' => $lq, 'effects' => $pet[1], 'description' => $from, 'source' => 'raid', 'raid_tier' => $t] + $petStats($lvl, 4));
                $item(['name' => "$short Sigil", 'rarity' => 4, 'slot' => Slot::Trinket->value, 'level_req' => $lq, 'effects' => ['crit_pct' => 4 + 2 * $t], 'description' => $from, 'source' => 'raid', 'raid_tier' => $t]);
                $item(['name' => "$short Charm", 'rarity' => 4, 'slot' => Slot::Trinket->value, 'level_req' => $lq, 'effects' => ['silver_pct' => 8 + 3 * $t, 'loot_pct' => 4 + $t], 'description' => $from, 'source' => 'raid', 'raid_tier' => $t]);
                // The raid's own Legendary: a rare prize for clearing it.
                [$ln, $ls, $lfx] = $legendary;
                $item(['name' => $ln, 'rarity' => 5, 'slot' => $ls, 'level_req' => $lq, 'effects' => $lfx, 'description' => "A rare prize for clearing $raid.", 'source' => 'raid', 'raid_tier' => $t] + $gearStats($ls, $lvl, 5, 1.1, 1.1, 1.1));
                // Weekly-only Legendaries: the best gear of the tier.
                $wfrom = "Won only by clearing $raid in the weekly raid.";
                $wl = (int) round($cfg['min'] + ($cfg['max'] - $cfg['min']) / 2);
                $item(['name' => $weekly[0], 'rarity' => 5, 'slot' => Slot::Weapon->value, 'level_req' => $lq, 'effects' => ['crit_pct' => 4 + 2 * $t, 'lifesteal_pct' => 2 + $t], 'description' => $wfrom, 'source' => 'weekly', 'raid_tier' => $t] + $gearStats(Slot::Weapon->value, $wl, 5, 1.2, 1.2, 1.2));
                $item(['name' => $weekly[1], 'rarity' => 5, 'slot' => Slot::Shield->value, 'level_req' => $lq, 'effects' => ['thorns_pct' => 6 + 2 * $t, 'pvp_def_pct' => 5 + 2 * $t], 'description' => $wfrom, 'source' => 'weekly', 'raid_tier' => $t] + $gearStats(Slot::Shield->value, $wl, 5, 1.2, 1.2, 1.2));
                $item(['name' => $weekly[2], 'rarity' => 5, 'slot' => Slot::Armour->value, 'level_req' => $lq, 'effects' => ['dodge_pct' => 3 + $t, 'thorns_pct' => 4 + $t], 'description' => $wfrom, 'source' => 'weekly', 'raid_tier' => $t] + $gearStats(Slot::Armour->value, $wl, 5, 1.2, 1.2, 1.2));
                $item(['name' => $weekly[3], 'rarity' => 5, 'slot' => Slot::Trinket->value, 'level_req' => $lq, 'effects' => ['crit_pct' => 6 + 2 * $t, 'xp_pct' => 2 + $t, 'silver_pct' => 10 + 3 * $t], 'description' => $wfrom, 'source' => 'weekly', 'raid_tier' => $t]);
            }
        }

        $this->command?->info("Content: {$this->items} items, {$this->enemies} enemies.");
    }
}
