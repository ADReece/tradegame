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
     * Reforged copies (with a suffix) are kept apart too, but not bound.
     */
    public function give(Character $c, int $itemId, int $qty = 1, bool $bound = false, int $plus = 0, ?int $petLevel = null, int $petXp = 0, string $suffix = ''): void
    {
        if ($itemId <= 0 || $qty <= 0) {
            return;
        }
        // No pet level given means a new pet (a drop, a crate, the forge...): each arrives a little below its owner's level.
        if ($petLevel === null) {
            if (! Item::find($itemId)?->isPet()) {
                $petLevel = 1;
            } else {
                for ($i = 0; $i < $qty; $i++) {
                    $this->give($c, $itemId, 1, $bound, $plus, max(1, (int) $c->level - random_int(0, config('game.pets.new_below'))), 0, $suffix);
                }

                return;
            }
        }
        $bound = $bound || ($plus > 0 && ! Item::find($itemId)?->upgradesTradeable());
        $row = $this->copy($c, $itemId, $plus, $petLevel, $petXp, $suffix)->lockForUpdate()->first();
        if ($row) {
            $row->quantity += $qty;
            $row->bound_quantity += $bound ? $qty : 0;
            $row->save();
        } else {
            InventoryItem::create(['character_id' => $c->id, 'item_id' => $itemId, 'plus' => $plus, 'pet_level' => $petLevel, 'pet_xp' => $petXp, 'suffix' => $suffix, 'quantity' => $qty, 'bound_quantity' => $bound ? $qty : 0]);
        }
    }

    /** The inventory row for one kind of copy: an item at a + level with a suffix (and, for pets, a pet level and experience). */
    private function copy(Character $c, int $itemId, int $plus = 0, int $petLevel = 1, int $petXp = 0, string $suffix = '')
    {
        return InventoryItem::where('character_id', $c->id)->where('item_id', $itemId)->where('plus', $plus)->where('pet_level', $petLevel)->where('pet_xp', $petXp)->where('suffix', $suffix);
    }

    /**
     * Removes items or throws when there are not enough. Using items spends
     * bound copies first; $tradeable removals (auction listings) may only take
     * unbound copies.
     */
    public function take(Character $c, int $itemId, int $qty = 1, bool $tradeable = false, int $plus = 0, int $petLevel = 1, int $petXp = 0, string $suffix = ''): void
    {
        $row = $this->copy($c, $itemId, $plus, $petLevel, $petXp, $suffix)->lockForUpdate()->first();
        if (! $row || $row->quantity < $qty || $qty <= 0) {
            if ($tradeable && ! $row && $suffix === ''
                && InventoryItem::where('character_id', $c->id)->where('item_id', $itemId)->where('plus', $plus)->where('suffix', '<>', '')->exists()) {
                throw new GameException('You only have reforged copies of that. Choose which one.');
            }
            if ($tradeable && $plus === 0 && $petLevel === 1 && $petXp === 0 && Item::find($itemId)?->isPet()
                && InventoryItem::where('character_id', $c->id)->where('item_id', $itemId)->where(fn ($q) => $q->where('plus', '>', 0)->orWhere('pet_level', '>', 1)->orWhere('pet_xp', '>', 0))->exists()) {
                throw new GameException('You only have levelled or upgraded copies of that pet. Choose which one.');
            }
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

    public function has(Character $c, int $itemId, int $qty = 1, int $plus = 0, int $petLevel = 1, int $petXp = 0, string $suffix = ''): bool
    {
        return (int) $this->copy($c, $itemId, $plus, $petLevel, $petXp, $suffix)->value('quantity') >= $qty;
    }

    /**
     * The best copy of an item in the bags (wearable first, then highest +,
     * pet level and pet experience, reforged before plain), optionally at a
     * given + and/or suffix. Null if none.
     *
     * @return array{plus:int, pet_level:int, pet_xp:int, suffix:string}|null
     */
    public function bestCopy(Character $c, int $itemId, ?int $plus = null, ?string $suffix = null): ?array
    {
        // Copies you can wear first (pets above your level can't be), then the best of those.
        $row = $c->inventory()->where('item_id', $itemId)->when($plus !== null, fn ($q) => $q->where('plus', $plus))
            ->when($suffix !== null, fn ($q) => $q->where('suffix', $suffix))
            ->orderByRaw('CASE WHEN pet_level <= ? THEN 0 ELSE 1 END', [(int) $c->level])
            ->orderByDesc('plus')->orderByDesc('pet_level')->orderByDesc('pet_xp')
            ->orderByRaw("CASE WHEN suffix = '' THEN 1 ELSE 0 END")->first();

        return $row ? ['plus' => (int) $row->plus, 'pet_level' => (int) $row->pet_level, 'pet_xp' => (int) $row->pet_xp, 'suffix' => (string) $row->suffix] : null;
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
     * is given; with $suffix, that reforged copy), putting whatever was there
     * back in the bags.
     */
    public function equip(Character $c, Item $item, ?int $plus = null, ?string $position = null, ?int $petLevel = null, ?int $petXp = null, ?string $suffix = null): void
    {
        if ($item->useActionEnum() !== UseAction::Wear || ! $item->slotEnum()->isWearable()) {
            throw new GameException('That cannot be equipped.');
        }
        if (! $item->isPet() && ! $c->meetsRequirement($item)) {
            $label = ['atk' => 'attack', 'def' => 'defence', 'level' => 'level'][$item->slotEnum()->requirement()];
            throw new GameException("You need {$item->level_req} $label to use {$item->name}.");
        }
        if ($petLevel === null || $petXp === null || $suffix === null) {
            $best = $this->bestCopy($c, $item->id, $plus, $suffix) ?? ['plus' => $plus ?? 0, 'pet_level' => 1, 'pet_xp' => 0, 'suffix' => $suffix ?? ''];
            if ($petLevel === null || $petXp === null) {
                [$petLevel, $petXp] = [$best['pet_level'], $best['pet_xp']];
            }
            [$plus, $suffix] = [$best['plus'], $best['suffix']];
        }
        $plus ??= 0;
        if ($item->isPet() && $petLevel > $c->level) {
            throw new GameException("That {$item->name} is level $petLevel. You can only wear pets up to your own level ({$c->level}).");
        }
        $slot = $this->positionFor($c, $item, $position);
        $this->take($c, $item->id, 1, plus: $plus, petLevel: $petLevel, petXp: $petXp, suffix: $suffix);
        $current = EquippedItem::where('character_id', $c->id)->where('slot', $slot)->first();
        $worn = ['item_id' => $item->id, 'plus' => $plus, 'pet_level' => $petLevel, 'pet_xp' => $petXp, 'suffix' => $suffix];
        if ($current) {
            $this->give($c, $current->item_id, plus: (int) $current->plus, petLevel: (int) $current->pet_level, petXp: (int) $current->pet_xp, suffix: (string) $current->suffix);
            $current->update($worn);
        } else {
            EquippedItem::create(['character_id' => $c->id, 'slot' => $slot] + $worn);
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
        $this->give($c, $current->item_id, plus: (int) $current->plus, petLevel: (int) $current->pet_level, petXp: (int) $current->pet_xp, suffix: (string) $current->suffix);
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
    public function use(Character $c, Item $item, BattleLog $log, ?int $plus = null, ?string $position = null, ?int $petLevel = null, ?int $petXp = null, ?string $suffix = null): void
    {
        $exact = $plus !== null && $petLevel !== null;
        if ($exact ? ! $this->has($c, $item->id, 1, $plus, $petLevel, $petXp ?? 0, $suffix ?? '') : $this->bestCopy($c, $item->id, $plus, $suffix) === null) {
            throw new GameException('You do not have that item.');
        }
        switch ($item->useActionEnum()) {
            case UseAction::Wear:
                if (! $exact) {
                    ['plus' => $plus, 'pet_level' => $petLevel, 'pet_xp' => $petXp, 'suffix' => $suffix] = $this->bestCopy($c, $item->id, $plus, $suffix);
                }
                $this->equip($c, $item, $plus, $position, $petLevel, $petXp ?? 0, $suffix ?? '');
                $log->add('equip', $item->withSuffix($suffix)->displayName().($plus ? " +$plus" : '').($item->isPet() && $petLevel > 1 ? " (Lv $petLevel)" : '').' equipped.', ['item_id' => $item->id, 'plus' => $plus, 'suffix' => $suffix ?? '']);

                return;
            case UseAction::Consume:
                if ($item->isElixir()) {
                    app(AlchemyService::class)->drink($c, $item, $log);

                    return;
                }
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

    public function salvage(Character $c, Item $item, int $qty, int $plus = 0, int $petLevel = 1, int $petXp = 0, string $suffix = ''): int
    {
        if (! $item->slotEnum()->isSalvageable()) {
            throw new GameException('Only gear, pets and trinkets can be salvaged.');
        }
        $qty = max(1, $qty);
        $this->take($c, $item->id, $qty, plus: $plus, petLevel: $petLevel, petXp: $petXp, suffix: $suffix);
        $dust = (config('game.salvage_dust')[$item->rarity] ?? 1) * $qty;
        $c->dust += $dust;
        $c->save();

        return $dust;
    }
}
