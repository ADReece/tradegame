<?php

namespace App\Services\Game;

use App\Enums\Rarity;
use App\Enums\Slot;
use App\Enums\UseAction;
use App\Game\Balance;
use App\Game\GameException;
use App\Game\Mention;
use App\Models\Character;
use App\Models\EquippedItem;
use App\Models\InventoryItem;
use App\Models\Item;
use App\Models\ItemUpgrade;
use App\Models\User;

/**
 * The workshop: upgrade gear from +1 to +15 with gold. Each attempt costs
 * more the higher the + you're aiming for (much more from +6) and the rarer
 * the item (config game.workshop), and may succeed, succeed
 * dramatically (+2), fail, or (from +10) fail and knock the item down a level.
 * Upgraded copies are bound to their owner.
 *
 * Weapons, shields and armour can also be reforged for gold (by the item's rarity),
 * rolling a random suffix ("of the Bear") with its own rarity and bonuses
 * (config game.reforge). Reforging again replaces the suffix.
 */
class WorkshopService
{
    public function __construct(
        private readonly Balance $balance,
        private readonly CharacterService $characters,
        private readonly InventoryService $inventory,
        private readonly ChatService $chat,
    ) {}

    /** What you could upgrade: worn gear first, then gear in your bags, with costs and odds. */
    public function view(Character $c): array
    {
        $c = $c->fresh(['equipped.item']);
        $worn = [];
        foreach (Slot::gearPositions() as $name => $position) {
            if ($item = $c->gear()[$position] ?? null) {
                $worn[] = ['where' => 'worn', 'slot' => $name, 'quantity' => 1] + $this->option($item);
            }
        }
        $bags = $c->inventory()->with('item')->get()
            ->filter(fn (InventoryItem $r) => $r->item->useActionEnum() === UseAction::Wear && $r->item->slotEnum()->isWearable())
            ->sortBy(fn (InventoryItem $r) => sprintf('%d-%02d-%s-%02d', 9 - $r->item->rarity, 99 - $r->plus, $r->item->name, 99 - $r->pet_level))
            ->map(fn (InventoryItem $r) => ['where' => 'bags', 'slot' => null, 'quantity' => (int) $r->quantity] + $this->option($r->item->copyFrom($r)))
            ->values()->all();

        return [
            'gold' => (int) $c->gold, 'silver' => (int) $c->silver, 'dust' => (int) $c->dust,
            'max_plus' => config('game.workshop.max_plus'), 'items' => array_merge($worn, $bags),
            'reforge' => ['odds' => $this->suffixOdds(), 'suffixes' => $this->suffixTable()],
        ];
    }

    /** @return array<int,float> chance (%) of rolling a suffix of each rarity */
    public function suffixOdds(): array
    {
        $odds = config('game.reforge.odds');
        $total = array_sum($odds) ?: 1;

        return array_map(fn ($w) => round($w * 100 / $total, 2), $odds);
    }

    /** Every suffix a reforge can roll, rarest last, with its chance and what it boosts. */
    private function suffixTable(): array
    {
        $odds = $this->suffixOdds();
        $perRarity = array_count_values(array_column(config('game.reforge.suffixes'), 'rarity'));
        $out = [];
        foreach (config('game.reforge.suffixes') as $key => $def) {
            $out[] = [
                'key' => $key, 'name' => $def['name'], 'rarity' => $def['rarity'], 'rarity_name' => Rarity::from($def['rarity'])->label(),
                'chance' => round(($odds[$def['rarity']] ?? 0) / max(1, $perRarity[$def['rarity']] ?? 1), 2),
                // Flat stats scale with the item's level, so only which ones.
                'stats' => array_keys($def['stats'] ?? []),
                'effect_lines' => array_values(array_map(fn ($k, $v) => sprintf(config("game.effects.$k"), $v), array_keys($def['effects'] ?? []), $def['effects'] ?? [])),
            ];
        }
        usort($out, fn ($a, $b) => [$a['rarity'], $a['name']] <=> [$b['rarity'], $b['name']]);

        return $out;
    }

    /** One upgradeable item: its next level's cost, odds and stats. */
    private function option(Item $item): array
    {
        $max = config('game.workshop.max_plus');
        $next = min($max, $item->plus + 1);
        $after = $item->withPlus($next); // keeps the pet level

        return [
            'item' => $item,
            'plus' => $item->plus,
            'suffix' => $item->suffix,
            'reforge_cost' => $this->reforgeCost($item),
            'pet_level' => $item->isPet() ? $item->petLevel : null,
            'pet_xp' => $item->isPet() ? $item->petXp : null,
            'maxed' => $item->plus >= $max,
            'cost' => $item->plus >= $max ? null : $this->cost($next, $item->rarity),
            'odds' => $item->plus >= $max ? null : $this->odds($item->plus),
            'next' => ['plus' => $next, 'atk' => $after->stat('atk'), 'def' => $after->stat('def'), 'hp' => $after->stat('hp'), 'effect_lines' => $after->effectLines()],
        ];
    }

    /** Gold for an attempt at +$target on an item of $rarity. */
    public function cost(int $target, int $rarity = 1): int
    {
        $cfg = config('game.workshop');
        $perLevel = end($cfg['gold_per_level']);
        foreach ($cfg['gold_per_level'] as $upTo => $gold) {
            if ($target <= $upTo) {
                $perLevel = $gold;
                break;
            }
        }

        return (int) ceil(round($target * $perLevel * ($cfg['rarity_mult'][$rarity] ?? 1), 6));
    }

    /** Chances (%) for an attempt from +$from: great (+2), success (+1), fail, and whether failing drops a level. */
    public function odds(int $from): array
    {
        $target = $from + 1;
        $success = (int) config("game.workshop.success.$target", 0);
        $great = $target < config('game.workshop.max_plus') ? (int) round($success * config('game.workshop.great_pct') / 100) : 0;

        return ['great' => $great, 'success' => $success - $great, 'fail' => 100 - $success, 'fail_drops' => $from >= config('game.workshop.drop_from')];
    }

    /**
     * One upgrade attempt on worn gear ($slot, e.g. 'weapon' or 'trinket2')
     * or a copy in your bags ($itemId at $plus, with $suffix).
     *
     * @return array{outcome:string, from:int, to:int, gold:int, item:Item}
     */
    public function upgrade(Character $character, ?string $slot, ?int $itemId, int $plus = 0, int $petLevel = 1, int $petXp = 0, string $suffix = ''): array
    {
        $r = $this->characters->locked($character, function (Character $c) use ($slot, $itemId, $plus, $petLevel, $petXp, $suffix) {
            if ($slot !== null) {
                $position = Slot::gearPositions()[$slot] ?? throw new GameException('Unknown gear slot.');
                $row = EquippedItem::where('character_id', $c->id)->where('slot', $position)->lockForUpdate()->first() ?? throw new GameException('Nothing is equipped there.');
                $item = $row->item->copyFrom($row)->withPlus(0);
                $from = (int) $row->plus;
            } else {
                $item = Item::find($itemId)?->withPet($petLevel, $petXp)->withSuffix($suffix) ?? throw new GameException('Unknown item.');
                if (! $this->inventory->has($c, $item->id, 1, $plus, $item->petLevel, $item->petXp, $item->suffix)) {
                    throw new GameException('You do not have that item.');
                }
                $from = $plus;
            }
            if (! $item->slotEnum()->isWearable()) {
                throw new GameException('Only gear, pets and trinkets can be upgraded.');
            }
            $max = config('game.workshop.max_plus');
            if ($from >= $max) {
                throw new GameException("{$item->name} is already +$max, as good as it gets.");
            }
            $cost = $this->cost($from + 1, $item->rarity);
            if ($c->gold < $cost) {
                throw new GameException('Upgrading to +'.($from + 1)." costs $cost gold. You have {$c->gold}.");
            }
            $c->gold -= $cost;

            $odds = $this->odds($from);
            $roll = $this->balance->rng()->int(1, 100);
            [$outcome, $to] = match (true) {
                $roll <= $odds['great'] => ['great', min($max, $from + 2)],
                $roll <= $odds['great'] + $odds['success'] => ['success', $from + 1],
                $odds['fail_drops'] => ['broke', $from - 1],
                default => ['fail', $from],
            };

            if ($to !== $from) {
                if ($slot !== null) {
                    $row->update(['plus' => $to]);
                    $c->unsetRelation('equipped');
                    $this->inventory->clampHp($c);
                } else {
                    // A bound copy stays bound (using takes bound copies first).
                    $wasBound = $this->bagCopyBound($c, $item, $from);
                    $this->inventory->take($c, $item->id, 1, plus: $from, petLevel: $item->petLevel, petXp: $item->petXp, suffix: $item->suffix);
                    $this->inventory->give($c, $item->id, 1, bound: $wasBound, plus: $to, petLevel: $item->petLevel, petXp: $item->petXp, suffix: $item->suffix);
                }
            }
            $c->save();

            return ['outcome' => $outcome, 'from' => $from, 'to' => $to, 'gold' => $cost, 'item' => $item->withPlus($to)];
        });

        $this->announceMilestone($character, $r);

        return $r;
    }

    /**
     * Records the gold spent on this upgrade attempt. When the item first reaches a level in
     * workshop.announce_at (e.g. +10, then +15) it is announced in world chat, with the gold
     * the player has spent upgrading that item so far. Failed attempts count towards the total.
     */
    private function announceMilestone(Character $character, array &$r): void
    {
        $item = $r['item'];
        $row = ItemUpgrade::firstOrCreate(['character_id' => $character->id, 'item_id' => $item->id]);
        $row->increment('gold_spent', $r['gold']);
        $r['gold_spent'] = $row->gold_spent;

        $milestone = collect(config('game.workshop.announce_at'))->filter(fn ($at) => $r['from'] < $at && $r['to'] >= $at && $at > $row->announced_plus)->max();
        if ($milestone === null || $r['to'] <= $r['from']) {
            return;
        }
        $row->update(['announced_plus' => $milestone]);

        $user = User::find($character->user_id);
        // Linked as the upgraded copy, so the tooltip shows its +N stats.
        [$who, $what] = [Mention::player($user), Mention::item($item)];
        $gold = number_format($row->gold_spent);
        $this->chat->system(($r['outcome'] === 'great' ? '💥' : '🔨')." {$who} upgraded their {$what}".($r['outcome'] === 'great' ? ' in one dramatic strike' : '')."! {$gold} gold spent upgrading it so far.", links: [$who, $what]);
    }

    /** Whether the bag stack of $item's copy at +$plus holds bound copies (using one takes a bound copy first). */
    private function bagCopyBound(Character $c, Item $item, int $plus): bool
    {
        return (int) InventoryItem::where('character_id', $c->id)->where('item_id', $item->id)->where('plus', $plus)
            ->where('pet_level', $item->petLevel)->where('pet_xp', $item->petXp)->where('suffix', $item->suffix)->value('bound_quantity') > 0;
    }

    /**
     * What one reforge of $item costs, or null if it can't carry a suffix.
     * A fixed amount of gold by the item's rarity.
     *
     * @return array{gold:int}|null
     */
    public function reforgeCost(Item $item): ?array
    {
        if (! $item->isReforgeable()) {
            return null;
        }

        return ['gold' => (int) (config('game.reforge.gold')[$item->rarity] ?? 0)];
    }

    /** Rolls a suffix: its rarity by config game.reforge.odds, then one of that rarity at random. */
    public function rollSuffix(): string
    {
        $odds = config('game.reforge.odds');
        $byRarity = [];
        foreach (config('game.reforge.suffixes') as $key => $def) {
            $byRarity[$def['rarity']][] = $key;
        }
        // Rolled in tenths of a percent so odds like 0.5 work.
        $roll = $this->balance->rng()->int(1, (int) round(array_sum($odds) * 10));
        $rarity = array_key_last($odds);
        foreach ($odds as $r => $weight) {
            $roll -= (int) round($weight * 10);
            if ($roll <= 0) {
                $rarity = $r;
                break;
            }
        }
        // Fall back to the nearest rarity below that has suffixes (in case the table has gaps).
        while ($rarity > 1 && empty($byRarity[$rarity])) {
            $rarity--;
        }

        return $this->balance->rng()->pick($byRarity[$rarity] ?? array_merge(...array_values($byRarity)));
    }

    /**
     * Reforges worn gear ($slot, e.g. 'weapon') or a copy in your bags
     * ($itemId at $plus with $suffix): pays gold and rolls a new
     * suffix, replacing any old one. A bound copy stays bound.
     *
     * @return array{from:string, to:string, gold:int, item:Item}
     */
    public function reforge(Character $character, ?string $slot, ?int $itemId, int $plus = 0, string $suffix = ''): array
    {
        $r = $this->characters->locked($character, function (Character $c) use ($slot, $itemId, $plus, $suffix) {
            if ($slot !== null) {
                $position = Slot::gearPositions()[$slot] ?? throw new GameException('Unknown gear slot.');
                $row = EquippedItem::where('character_id', $c->id)->where('slot', $position)->lockForUpdate()->first() ?? throw new GameException('Nothing is equipped there.');
                $item = $row->item->copyFrom($row);
            } else {
                $item = Item::find($itemId)?->withPlus($plus)->withSuffix($suffix) ?? throw new GameException('Unknown item.');
                if (! $item->isReforgeable()) {
                    throw new GameException('Only weapons, shields and armour can be reforged.');
                }
                if (($suffix !== '' && $item->suffix !== $suffix) || ! $this->inventory->has($c, $item->id, 1, $item->plus, suffix: $item->suffix)) {
                    throw new GameException('You do not have that item.');
                }
            }
            $cost = $this->reforgeCost($item) ?? throw new GameException('Only weapons, shields and armour can be reforged.');
            if ($c->gold < $cost['gold']) {
                throw new GameException('Reforging '.$item->name.' costs '.number_format($cost['gold']).' gold. You have '.number_format($c->gold).' gold.');
            }
            $c->gold -= $cost['gold'];
            $to = $this->rollSuffix();

            if ($slot !== null) {
                $row->update(['suffix' => $to]);
                $c->unsetRelation('equipped');
                $this->inventory->clampHp($c);
            } else {
                $wasBound = $this->bagCopyBound($c, $item, $item->plus);
                $this->inventory->take($c, $item->id, 1, plus: $item->plus, suffix: $item->suffix);
                $this->inventory->give($c, $item->id, 1, bound: $wasBound, plus: $item->plus, suffix: $to);
            }
            $c->save();

            return ['from' => $item->suffix, 'to' => $to, 'gold' => $cost['gold'], 'item' => $item->withSuffix($to)];
        });

        $def = $r['item']->suffixDef();
        if ($def['rarity'] >= config('game.reforge.announce_from')) {
            $user = User::find($character->user_id);
            [$who, $what] = [Mention::player($user), Mention::item($r['item'])];
            $this->chat->system("✨ {$who} reforged their {$what}!", links: [$who, $what]);
        }

        return $r;
    }
}
