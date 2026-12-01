<?php

namespace App\Services\Game;

use App\Enums\Slot;
use App\Enums\UseAction;
use App\Game\BattleLog;
use App\Game\GameException;
use App\Models\Character;
use App\Models\EquippedItem;
use App\Models\InventoryItem;
use App\Models\Item;

/** Inventory and gear. Callers hold the character lock (CharacterService::locked). */
class InventoryService
{
    /**
     * Adds items. Bound items (the starter pack) can be used but never traded.
     * Upgraded copies (+1 and up) are kept apart; upgraded weapons, shields
     * and armour are always bound, upgraded pets and trinkets are not.
     */
    public function give(Character $c, int $itemId, int $qty = 1, bool $bound = false, int $plus = 0): void
    {
        if ($itemId <= 0 || $qty <= 0) {
            return;
        }
        $bound = $bound || ($plus > 0 && ! Item::find($itemId)?->upgradesTradeable());
        $row = InventoryItem::where('character_id', $c->id)->where('item_id', $itemId)->where('plus', $plus)->lockForUpdate()->first();
        if ($row) {
            $row->quantity += $qty;
            $row->bound_quantity += $bound ? $qty : 0;
            $row->save();
        } else {
            InventoryItem::create(['character_id' => $c->id, 'item_id' => $itemId, 'plus' => $plus, 'quantity' => $qty, 'bound_quantity' => $bound ? $qty : 0]);
        }
    }

    /**
     * Removes items or throws when there are not enough. Using items spends
     * bound copies first; $tradeable removals (auction listings) may only take
     * unbound copies.
     */
    public function take(Character $c, int $itemId, int $qty = 1, bool $tradeable = false, int $plus = 0): void
    {
        $row = InventoryItem::where('character_id', $c->id)->where('item_id', $itemId)->where('plus', $plus)->lockForUpdate()->first();
        if (! $row || $row->quantity < $qty || $qty <= 0) {
            if ($tradeable && $plus === 0 && InventoryItem::where('character_id', $c->id)->where('item_id', $itemId)->where('plus', '>', 0)->exists()) {
                throw new GameException(Item::find($itemId)?->upgradesTradeable()
                    ? 'You only have upgraded copies of that. Choose which + level to trade.'
                    : 'Upgraded weapons, shields and armour are bound to you and cannot be sold or traded.');
            }
            throw new GameException('You do not have '.($qty > 1 ? 'that many' : 'that item').'.');
        }
        if ($tradeable) {
            $free = $row->quantity - $row->bound_quantity;
            if ($free < $qty) {
                throw new GameException(match (true) {
                    $plus > 0 && $free === 0 => 'Upgraded weapons, shields and armour are bound to you and cannot be sold or traded.',
                    $free === 0 => 'Starter pack items are bound to you and cannot be sold or traded.',
                    default => "Only $free of these can be sold or traded. Starter pack items are bound to you.",
                });
            }
        } else {
            $row->bound_quantity = max(0, $row->bound_quantity - $qty);
        }
        if ($row->quantity === $qty) {
            $row->delete();
        } else {
            $row->quantity -= $qty;
            $row->save();
        }
    }

    public function has(Character $c, int $itemId, int $qty = 1, int $plus = 0): bool
    {
        return (int) $c->inventory()->where('item_id', $itemId)->where('plus', $plus)->value('quantity') >= $qty;
    }

    /** The highest upgrade level of $item in the inventory, or null if there is none. */
    public function bestPlus(Character $c, int $itemId): ?int
    {
        $plus = $c->inventory()->where('item_id', $itemId)->max('plus');

        return $plus === null ? null : (int) $plus;
    }

    /**
     * Where an item would be worn. Trinkets fill an empty trinket slot first;
     * with both full, $position ('trinket' or 'trinket2') picks which to
     * replace (the first by default).
     */
    public function positionFor(Character $c, Item $item, ?string $position = null): int
    {
        if ($item->slotEnum() !== Slot::Trinket) {
            return $item->slot;
        }
        if ($position !== null) {
            return Slot::gearPositions()[$position] ?? throw new GameException('Choose trinket or trinket2.');
        }
        $worn = $c->gear();
        foreach ([Slot::Trinket->value, Slot::TRINKET_2] as $p) {
            if (! isset($worn[$p])) {
                return $p;
            }
        }

        return Slot::Trinket->value;
    }

    /**
     * Wears an item from the inventory (its best upgraded copy unless $plus
     * is given), putting whatever was there back in the bags.
     */
    public function equip(Character $c, Item $item, ?int $plus = null, ?string $position = null): void
    {
        if ($item->useActionEnum() !== UseAction::Wear || ! $item->slotEnum()->isWearable()) {
            throw new GameException('That cannot be equipped.');
        }
        if (! $c->meetsRequirement($item)) {
            $label = ['atk' => 'attack', 'def' => 'defence', 'level' => 'level'][$item->slotEnum()->requirement()];
            throw new GameException("You need {$item->level_req} $label to use {$item->name}.");
        }
        $plus ??= $this->bestPlus($c, $item->id) ?? 0;
        $slot = $this->positionFor($c, $item, $position);
        $this->take($c, $item->id, 1, plus: $plus);
        $current = EquippedItem::where('character_id', $c->id)->where('slot', $slot)->first();
        if ($current) {
            $this->give($c, $current->item_id, plus: (int) $current->plus);
            $current->update(['item_id' => $item->id, 'plus' => $plus]);
        } else {
            EquippedItem::create(['character_id' => $c->id, 'slot' => $slot, 'item_id' => $item->id, 'plus' => $plus]);
        }
        $c->unsetRelation('equipped');
        $this->clampHp($c);
    }

    /** Takes off whatever is worn at $position (an equipped slot, see Slot::gearPositions()). */
    public function unequip(Character $c, int $position): void
    {
        $current = EquippedItem::where('character_id', $c->id)->where('slot', $position)->first();
        if (! $current) {
            throw new GameException('Nothing is equipped there.');
        }
        $this->give($c, $current->item_id, plus: (int) $current->plus);
        $current->delete();
        $c->unsetRelation('equipped');
        $this->clampHp($c);
    }

    /** Keeps HP within a (possibly lower) max after a gear change. */
    public function clampHp(Character $c): void
    {
        $c->hp = min($c->hp, $c->effectiveMaxHp());
        $c->save();
    }

    /** Uses an item: wears gear, drinks potions. Crates are opened via CrateService. */
    public function use(Character $c, Item $item, BattleLog $log, ?int $plus = null, ?string $position = null): void
    {
        if ($plus !== null ? ! $this->has($c, $item->id, 1, $plus) : $this->bestPlus($c, $item->id) === null) {
            throw new GameException('You do not have that item.');
        }
        switch ($item->useActionEnum()) {
            case UseAction::Wear:
                $plus ??= $this->bestPlus($c, $item->id);
                $this->equip($c, $item, $plus, $position);
                $log->add('equip', "{$item->name}".($plus ? " +$plus" : '').' equipped.', ['item_id' => $item->id, 'plus' => $plus]);

                return;
            case UseAction::Consume:
                $fx = $item->consumeEffects();
                $msgs = [];
                $maxHp = $c->effectiveMaxHp();
                if (! empty($fx['hp_pct'])) {
                    $heal = (int) ceil($maxHp * $fx['hp_pct'] / 100);
                    $c->hp = min($maxHp, $c->hp + $heal);
                    $msgs[] = "restored $heal HP";
                }
                if (! empty($fx['hp'])) {
                    $c->hp = min($maxHp, $c->hp + $fx['hp']);
                    $msgs[] = "restored {$fx['hp']} HP";
                }
                if (! empty($fx['energy'])) {
                    $c->energy = min($c->max_energy, $c->energy + $fx['energy']);
                    $msgs[] = "restored {$fx['energy']} energy";
                }
                if (! empty($fx['gold'])) {
                    $c->gold += $fx['gold'];
                    $msgs[] = "gained {$fx['gold']} gold";
                }
                $this->take($c, $item->id);
                $c->save();
                $log->add('consume', "You use {$item->name} and ".($msgs ? implode(', ', $msgs) : 'feel nothing').'.', ['item_id' => $item->id] + $fx);

                return;
            case UseAction::Open:
                throw new GameException('Open crates from the Crates page.');
            default:
                throw new GameException('That item cannot be used.');
        }
    }

    public function salvage(Character $c, Item $item, int $qty, int $plus = 0): int
    {
        if (! $item->slotEnum()->isSalvageable()) {
            throw new GameException('Only gear, pets and trinkets can be salvaged.');
        }
        $qty = max(1, $qty);
        $this->take($c, $item->id, $qty, plus: $plus);
        $dust = (config('game.salvage_dust')[$item->rarity] ?? 1) * $qty;
        $c->dust += $dust;
        $c->save();

        return $dust;
    }
}
