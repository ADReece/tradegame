<?php

namespace App\Game;

/**
 * The balance settings an admin may edit, grouped for the admin panel. Each
 * field is a path under config game.*: a number, a map of numbers with fixed
 * keys (e.g. one per rarity) or a list of numbers of fixed length.
 */
final class BalanceSchema
{
    public const RARITIES = [1 => 'Common', 2 => 'Uncommon', 3 => 'Rare', 4 => 'Epic', 5 => 'Legendary', 6 => 'Mythic'];

    /** @return list<array{key:string, label:string, fields:list<array{path:string, label:string, hint:string, type:string, min?:float, max?:float}>}> */
    public static function groups(): array
    {
        return [
            ['key' => 'rarity', 'label' => 'Rarity and levels', 'fields' => [
                self::map('rarity_min_level', 'Lowest item level per rarity', 'No item of this rarity exists below this level.', 1, 200),
                self::list('gear_tier_levels', 'Gear tier levels', 'The level each gear tier starts at. Hunt creatures are sized to these.', 1, 200) + ['ascending' => true],
                self::num('level_cap', 'Level cap', 'Highest character level.', 1, 500),
                self::num('leveling.level_mult', 'Experience curve multiplier', 'Scales the experience needed per level.', 0.1, 20),
            ]],
            ['key' => 'loot', 'label' => 'Hunt drops and chances', 'fields' => [
                self::map('hunt_rarity_roll', 'Creature rarity roll (per mille)', 'Chance in 1,000 that the rarest creature allowed in a hunt is this rarity. The rest are Common.', 0, 1000),
                self::map('loot_chance', 'Gear drop chance (0–1)', 'Chance a won fight drops gear, by creature rarity. The loot_pct effect is added.', 0, 1),
                self::map('drop_weights', 'Dropped item rarity weights', 'Relative odds of each rarity for a dropped item, never above the creature’s own.', 0, 1000000) + ['positive_total' => true],
                self::map('crate_chance', 'Crate drop chance (0–1)', 'Chance a won fight drops a crate, by creature rarity (times 1 + crate_pct%).', 0, 1),
                self::num('potion_drop_pct', 'Potion drop chance (%)', 'Chance of a potion after a won fight.', 0, 100),
                self::map('gold_drops', 'Gold drop chance (%)', 'Gold amount → chance (%) per won fight. Largest amount checked first.', 0, 100),
                self::num('announce_drop_rarity', 'Announce drops from rarity', 'Drops of this rarity (1 Common … 6 Mythic) or rarer are announced in world chat.', 1, 7),
            ]],
            ['key' => 'items', 'label' => 'Item stats', 'fields' => [
                self::map('item_rarity_mult', 'Stat multiplier by rarity', 'Scales gear and pet stats. Applied to items by “Recalculate items”.', 0.1, 20),
                self::map('gear_stat_per_level.weapon', 'Weapon stats per level', 'Attack, defence and HP per item level at Common.', 0, 20),
                self::map('gear_stat_per_level.shield', 'Shield stats per level', 'Attack, defence and HP per item level at Common.', 0, 20),
                self::map('gear_stat_per_level.armour', 'Armour stats per level', 'Attack, defence and HP per item level at Common.', 0, 20),
                self::map('pet_stat_per_level', 'Pet stats per level', 'Attack, defence and HP per pet level at Common.', 0, 20),
            ]],
            ['key' => 'enemies', 'label' => 'Enemies and combat', 'fields' => [
                self::map('enemy_curve', 'Hunt creature stat curve', 'Shape of creature HP, attack and defence by level (see config/game.php).', 0, 1000),
                self::map('hunt_rarity_mult', 'Hunt creature stats by rarity', 'Multiplies creature stats by its rarity.', 0.1, 50),
                self::map('enemy_rarity_mult', 'Rewards and raid boss stats by rarity', 'Multiplies experience, silver and raid boss stats.', 0.1, 50),
                self::map('hunt_combat', 'Hunt damage formula', 'Armour and level-gap terms of hunt damage.', 0, 1000),
                self::list('hunt_combat.variance', 'Hunt damage variance (%)', 'Lowest and highest share of attack a blow deals.', 0, 1000) + ['ascending' => true],
                self::num('max_rounds', 'Rounds before a draw', 'Hunt fights end in a draw after this many rounds.', 1, 1000),
                self::num('hunt.min_win_pct', 'Lowest hunt win chance (%)', 'Weaker creatures are picked if your chance falls below this.', 0, 100),
            ]],
            ['key' => 'crates', 'label' => 'Crates', 'fields' => [
                self::map('crate_tiers.1.odds', 'Tier 1 odds (%)', 'Uncommon to Mythic.', 0, 100),
                self::map('crate_tiers.2.odds', 'Tier 2 odds (%)', 'Uncommon to Mythic.', 0, 100),
                self::map('crate_tiers.3.odds', 'Tier 3 odds (%)', 'Uncommon to Mythic.', 0, 100),
                self::map('crate_tiers.4.odds', 'Tier 4 odds (%)', 'Uncommon to Mythic.', 0, 100),
                self::num('pity_threshold', 'Pity threshold', 'Guaranteed Legendary+ after this many openings without one.', 2, 1000),
                self::num('pity_mythic_pct', 'Pity Mythic chance (%)', 'Chance a pity prize is Mythic rather than Legendary.', 0, 100),
            ]],
            ['key' => 'workshop', 'label' => 'Workshop and reforge', 'fields' => [
                self::map('workshop.gold_per_level', 'Upgrade gold per target level', 'Band (up to +N) → gold per target level.', 0, 10000),
                self::map('workshop.rarity_mult', 'Upgrade cost by rarity', 'Multiplies the upgrade cost.', 0, 100),
                self::map('workshop.success', 'Upgrade success chance (%)', 'Chance to reach each level.', 0, 100),
                self::num('workshop.great_pct', 'Great success share (%)', 'Share of successes that jump +2.', 0, 100),
                self::num('workshop.drop_from', 'Failure drops a level from', 'Failing from this level or higher loses a level.', 1, 100),
                self::num('workshop.stat_pct', 'Stats per + (%)', 'Each + adds this share of base stats.', 0, 100),
                self::num('workshop.effect_pct', 'Effects per + (%)', 'Each + adds this share to bonus effects.', 0, 100),
                self::map('reforge.odds', 'Suffix rarity odds (%)', 'Chance a reforge rolls a suffix of each rarity.', 0, 100) + ['positive_total' => true],
                self::map('reforge.gold', 'Reforge gold by item rarity', 'Fixed gold per reforge.', 0, 10000),
                self::map('reforge.stat_power', 'Suffix stat power by rarity', 'Flat suffix stats per item level.', 0, 10),
                self::map('salvage_dust', 'Salvage dust by rarity', 'Dust per salvaged item.', 0, 100000),
            ]],
            ['key' => 'raids', 'label' => 'Raids and world boss', 'fields' => [
                self::num('raids.legendary_per_mille', 'Legendary instead of Epic (per mille)', 'Chance in 1,000 that a raid or world-boss Epic becomes Legendary.', 0, 1000),
                self::num('raids.weekly_legendary_per_mille', 'Weekly raid Legendary (per mille)', 'The same chance on weekly raids.', 0, 1000),
                self::num('raids.epic_min_share_pct', 'Least damage share for loot (%)', 'Share of the damage needed to earn a raid Epic.', 0, 100),
            ]],
            ['key' => 'economy', 'label' => 'Training, energy and economy', 'fields' => [
                self::num('train_gold_every', 'Gold training every N levels', 'Every Nth training level costs its number in gold. 0 turns it off.', 0, 100),
                self::map('energy', 'Energy costs', 'Energy per action.', 0, 1000),
                self::map('regen', 'Regeneration', 'HP % and energy per minute; most minutes counted offline.', 0, 100000),
                self::map('daily', 'Daily reward', 'Gold, and silver per level plus base.', 0, 100000),
                self::num('starter_gold', 'Starter gold', 'Gold a new character starts with.', 0, 100000),
            ]],
        ];
    }

    /** @return array<string, array> fields keyed by path */
    public static function fields(): array
    {
        $out = [];
        foreach (self::groups() as $g) {
            foreach ($g['fields'] as $f) {
                $out[$f['path']] = $f;
            }
        }

        return $out;
    }

    private static function num(string $path, string $label, string $hint, float $min, float $max): array
    {
        return compact('path', 'label', 'hint', 'min', 'max') + ['type' => 'number'];
    }

    private static function map(string $path, string $label, string $hint, float $min, float $max): array
    {
        return compact('path', 'label', 'hint', 'min', 'max') + ['type' => 'map'];
    }

    private static function list(string $path, string $label, string $hint, float $min, float $max): array
    {
        return compact('path', 'label', 'hint', 'min', 'max') + ['type' => 'list'];
    }
}
