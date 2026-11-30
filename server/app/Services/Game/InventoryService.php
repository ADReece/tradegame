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
    /** Adds items. Bound items (the starter pack) can be used but never traded. */
    public function give(Character $c, int $itemId, int $qty = 1, bool $bound = false): void
    {
        if ($itemId <= 0 || $qty <= 0) {
            return;
        }
        $row = InventoryItem::where('character_id', $c->id)->where('item_id', $itemId)->lockForUpdate()->first();
        if ($row) {
            $row->quantity += $qty;
            $row->bound_quantity += $bound ? $qty : 0;
            $row->save();
        } else {
            InventoryItem::create(['character_id' => $c->id, 'item_id' => $itemId, 'quantity' => $qty, 'bound_quantity' => $bound ? $qty : 0]);
        }
    }

    /**
     * Removes items or throws when there are not enough. Using items spends
     * bound copies first; $tradeable removals (auction listings) may only take
     * unbound copies.
     */
    public function take(Character $c, int $itemId, int $qty = 1, bool $tradeable = false): void
    {
        $row = InventoryItem::where('character_id', $c->id)->where('item_id', $itemId)->lockForUpdate()->first();
        if (! $row || $row->quantity < $qty || $qty <= 0) {
            throw new GameException('You do not have '.($qty > 1 ? 'that many' : 'that item').'.');
        }
        if ($tradeable) {
            $free = $row->quantity - $row->bound_quantity;
            if ($free < $qty) {
                throw new GameException($free === 0
                    ? 'Starter pack items are bound to you and cannot be sold or traded.'
                    : "Only $free of these can be sold or traded. Starter pack items are bound to you.");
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

    public function has(Character $c, int $itemId, int $qty = 1): bool
    {
        return $c->quantityOf($itemId) >= $qty;
    }

    /** Wears an item from the inventory, returning whatever was in the slot. */
    public function equip(Character $c, Item $item): void
    {
        if ($item->useActionEnum() !== UseAction::Wear || ! $item->slotEnum()->isWearable()) {
            throw new GameException('That cannot be equipped.');
        }
        if (! $c->meetsRequirement($item)) {
            $label = ['atk' => 'attack', 'def' => 'defence', 'level' => 'level'][$item->slotEnum()->requirement()];
            throw new GameException("You need {$item->level_req} $label to use {$item->name}.");
        }
        $this->take($c, $item->id);
        $current = EquippedItem::where('character_id', $c->id)->where('slot', $item->slot)->first();
        if ($current) {
            $this->give($c, $current->item_id);
            $current->update(['item_id' => $item->id]);
        } else {
            EquippedItem::create(['character_id' => $c->id, 'slot' => $item->slot, 'item_id' => $item->id]);
        }
        $c->unsetRelation('equipped');
        $this->clampHp($c);
    }

    public function unequip(Character $c, Slot $slot): void
    {
        $current = EquippedItem::where('character_id', $c->id)->where('slot', $slot->value)->first();
        if (! $current) {
            throw new GameException('Nothing is equipped there.');
        }
        $this->give($c, $current->item_id);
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
    public function use(Character $c, Item $item, BattleLog $log): void
    {
        if (! $this->has($c, $item->id)) {
            throw new GameException('You do not have that item.');
        }
        switch ($item->useActionEnum()) {
            case UseAction::Wear:
                $this->equip($c, $item);
                $log->add('equip', "{$item->name} equipped.", ['item_id' => $item->id]);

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

    public function salvage(Character $c, Item $item, int $qty): int
    {
        if (! $item->slotEnum()->isSalvageable()) {
            throw new GameException('Only gear, pets and trinkets can be salvaged.');
        }
        $qty = max(1, $qty);
        $this->take($c, $item->id, $qty);
        $dust = (config('game.salvage_dust')[$item->rarity] ?? 1) * $qty;
        $c->dust += $dust;
        $c->save();

        return $dust;
    }
}
