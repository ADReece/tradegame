<?php

namespace App\Services\Game;

use App\Enums\Slot;
use App\Game\Balance;
use App\Game\GameException;
use App\Models\Character;
use App\Models\EquippedItem;
use App\Models\InventoryItem;
use App\Models\Item;
use App\Models\PetMission;

/**
 * Pets: level them up with gold (never past your own level), or send spare pets from your bags
 * on missions (30 minutes to 24 hours) that bring back silver, gear,
 * potions, sometimes a crate or gold, and pet experience. Pet experience
 * levels a pet up for free once it fills, and makes gold levelling cheaper.
 */
class PetService
{
    public function __construct(
        private readonly Balance $balance,
        private readonly CharacterService $characters,
        private readonly InventoryService $inventory,
    ) {}

    /** Pet experience needed to reach $target from the level below. */
    public static function xpFor(int $target): int
    {
        return config('game.pets.xp_per_level') * $target;
    }

    /** Gold to level up to $target, less the share of experience already earned toward it. */
    public static function goldFor(int $target, int $xp): int
    {
        $full = config('game.pets.gold_per_level') * $target;

        return (int) max(0, ceil($full * (1 - min($xp, self::xpFor($target)) / self::xpFor($target))));
    }

    /**
     * Adds pet experience, levelling up as it fills, but never past $cap (the
     * owner's level): at the cap the bar fills and waits for its owner.
     *
     * @return array{0:int, 1:int, 2:int} [level, xp, levels gained]
     */
    public static function addXp(int $level, int $xp, int $gain, int $cap): array
    {
        $cap = min($cap, config('game.pets.max_level'));
        $xp += $gain;
        $gained = 0;
        while ($level < $cap && $xp >= self::xpFor($level + 1)) {
            $xp -= self::xpFor($level + 1);
            $level++;
            $gained++;
        }

        return [$level, min($xp, self::xpFor($level + 1)), $gained];
    }

    /** Your worn pet, the pets in your bags, and your missions. */
    public function view(Character $c): array
    {
        $c = $c->fresh(['equipped.item']);
        $card = function (Item $pet, string $where, int $quantity = 1) use ($c) {
            $max = min((int) $c->level, config('game.pets.max_level')); // a pet can't outgrow its owner
            $next = $pet->petLevel + 1;

            return [
                'where' => $where,
                'quantity' => $quantity,
                'item' => $pet,
                'plus' => $pet->plus,
                'pet_level' => $pet->petLevel,
                'pet_xp' => $pet->petXp,
                'maxed' => $pet->petLevel >= $max,
                'too_high' => $pet->petLevel > $c->level,
                'xp_next' => $pet->petLevel >= $max ? null : self::xpFor($next),
                'level_cost' => $pet->petLevel >= $max ? null : self::goldFor($next, $pet->petXp),
                'next' => $pet->petLevel >= $max ? null : (fn ($n) => ['atk' => $n->stat('atk'), 'def' => $n->stat('def'), 'hp' => $n->stat('hp'), 'effect_lines' => $n->effectLines()])($pet->withPet($next)),
            ];
        };
        $worn = ($w = $c->gear()[Slot::Pet->value] ?? null) ? [$card($w, 'worn')] : [];
        $bags = $c->inventory()->with('item')->get()->filter(fn (InventoryItem $r) => $r->item->isPet())
            ->sortBy(fn (InventoryItem $r) => sprintf('%d-%02d-%02d-%s', 9 - $r->item->rarity, 99 - $r->pet_level, 99 - $r->plus, $r->item->name))
            ->map(fn (InventoryItem $r) => $card($r->item->withPlus((int) $r->plus)->withPet((int) $r->pet_level, (int) $r->pet_xp), 'bags', (int) $r->quantity))->values()->all();
        $missions = PetMission::with('item')->where('character_id', $c->id)->where(fn ($q) => $q->where('status', 'away')->orWhere('returned_at', '>', now()->subDay()))
            ->latest('id')->limit(20)->get()->map(fn (PetMission $m) => [
                'id' => $m->id,
                'pet' => $m->pet(),
                'minutes' => $m->minutes,
                'ends_at' => $m->ends_at->toIso8601String(),
                'status' => $m->status === 'away' ? ($m->isBack() ? 'back' : 'away') : 'collected',
                'rewards' => $m->rewards,
            ])->values();

        return [
            'pets' => array_merge($worn, $bags),
            'missions' => $missions,
            'durations' => config('game.pets.mission_minutes'),
            'max_missions' => config('game.pets.max_missions'),
            'max_level' => min((int) $c->level, config('game.pets.max_level')),
            'gold' => (int) $c->gold,
        ];
    }

    /**
     * Levels up your worn pet ($worn) or one in your bags (by item and copy)
     * for gold. @return array{item:Item, from:int, to:int, gold:int}
     */
    public function levelUp(Character $character, bool $worn, ?int $itemId = null, int $plus = 0, int $petLevel = 1, int $petXp = 0): array
    {
        return $this->characters->locked($character, function (Character $c) use ($worn, $itemId, $plus, $petLevel, $petXp) {
            if ($worn) {
                $row = EquippedItem::where('character_id', $c->id)->where('slot', Slot::Pet->value)->lockForUpdate()->first() ?? throw new GameException('You are not wearing a pet.');
                $pet = $row->item->withPlus((int) $row->plus)->withPet((int) $row->pet_level, (int) $row->pet_xp);
            } else {
                $pet = Item::find($itemId)?->withPlus($plus)->withPet($petLevel, $petXp) ?? throw new GameException('Unknown item.');
                if (! $pet->isPet()) {
                    throw new GameException('Only pets have levels.');
                }
                if (! $this->inventory->has($c, $pet->id, 1, $plus, $petLevel, $petXp)) {
                    throw new GameException('You do not have that pet.');
                }
            }
            if ($pet->petLevel >= $c->level) {
                throw new GameException("{$pet->name} is level {$pet->petLevel}. A pet can't grow past your own level ({$c->level}).");
            }
            $to = $pet->petLevel + 1;
            $cost = self::goldFor($to, $pet->petXp);
            if ($c->gold < $cost) {
                throw new GameException("Training {$pet->name} to level $to costs $cost gold. You have {$c->gold}.");
            }
            $c->gold -= $cost;
            if ($worn) {
                $row->update(['pet_level' => $to, 'pet_xp' => 0]);
                $c->unsetRelation('equipped');
            } else {
                $bound = $this->boundCopy($c, $pet);
                $this->inventory->take($c, $pet->id, 1, plus: $plus, petLevel: $petLevel, petXp: $petXp);
                $this->inventory->give($c, $pet->id, 1, bound: $bound, plus: $plus, petLevel: $to);
            }
            $c->save();

            return ['item' => $pet->withPet($to), 'from' => $pet->petLevel, 'to' => $to, 'gold' => $cost];
        });
    }

    /** Sends a pet from your bags on a mission of $minutes. */
    public function send(Character $character, int $itemId, int $plus, int $petLevel, int $petXp, int $minutes): PetMission
    {
        if (! in_array($minutes, config('game.pets.mission_minutes'), true)) {
            throw new GameException('Choose a mission length from the list.');
        }

        return $this->characters->locked($character, function (Character $c) use ($itemId, $plus, $petLevel, $petXp, $minutes) {
            $pet = Item::find($itemId)?->withPlus($plus)->withPet($petLevel, $petXp) ?? throw new GameException('Unknown item.');
            if (! $pet->isPet()) {
                throw new GameException('Only pets go on missions.');
            }
            if (PetMission::where('character_id', $c->id)->where('status', 'away')->count() >= config('game.pets.max_missions')) {
                throw new GameException('You already have '.config('game.pets.max_missions').' pets out on missions. Collect one first.');
            }
            if (! $this->inventory->has($c, $pet->id, 1, $plus, $petLevel, $petXp)) {
                throw new GameException('That pet is not in your bags. Take it off first if you are wearing it.');
            }
            $bound = $this->boundCopy($c, $pet);
            $this->inventory->take($c, $pet->id, 1, plus: $plus, petLevel: $petLevel, petXp: $petXp);

            return PetMission::create([
                'character_id' => $c->id, 'item_id' => $pet->id, 'plus' => $plus, 'pet_level' => $petLevel, 'pet_xp' => $petXp,
                'bound' => $bound, 'minutes' => $minutes, 'ends_at' => now()->addMinutes($minutes), 'status' => 'away',
            ]);
        });
    }

    /**
     * Collects every pet that is back: rolls what it found, gives it all to
     * you, and returns the pet to your bags with its new experience.
     *
     * @return list<array> one summary per mission collected
     */
    public function collect(Character $character): array
    {
        return $this->characters->locked($character, function (Character $c) {
            $out = [];
            foreach (PetMission::with('item')->where('character_id', $c->id)->where('status', 'away')->where('ends_at', '<=', now())->lockForUpdate()->get() as $m) {
                $r = $this->rewards($c, $m);
                $c->silver += $r['silver'];
                $c->gold += $r['gold'];
                foreach ($r['items'] as $id => $qty) {
                    $this->inventory->give($c, $id, $qty);
                }
                [$level, $xp, $gained] = self::addXp((int) $m->pet_level, (int) $m->pet_xp, $r['pet_xp'], (int) $c->level);
                $this->inventory->give($c, $m->item_id, 1, bound: $m->bound, plus: (int) $m->plus, petLevel: $level, petXp: $xp);
                $r['pet_level'] = $level;
                $r['levels_gained'] = $gained;
                $r['item_names'] = Item::whereIn('id', array_keys($r['items']))->pluck('name', 'id')->all();
                $m->update(['status' => 'returned', 'returned_at' => now(), 'rewards' => $r]);
                $out[] = ['id' => $m->id, 'pet' => $m->item->withPlus((int) $m->plus)->withPet($level, $xp), 'rewards' => $r];
            }
            $c->save();

            return $out;
        });
    }

    /**
     * What a mission brings back. Longer missions, higher pet levels and
     * rarer pets bring more; the character's level sets the tier of the loot.
     *
     * @return array{silver:int, gold:int, pet_xp:int, items:array<int,int>}
     */
    public function rewards(Character $c, PetMission $m): array
    {
        $rng = $this->balance->rng();
        $h = $m->minutes / 60;
        // Rarer pets find more; a pet below your level finds less (down to half).
        $boost = (0.5 + 0.5 * min(1, $m->pet_level / max(1, $c->level))) * (1 + 0.1 * max(0, $m->item->rarity - 1));
        $silver = (int) round((15 + 6 * $c->level) * $h ** 0.85 * $boost * $rng->int(80, 120) / 100);
        $items = [];
        $add = function (?Item $i) use (&$items) {
            if ($i) {
                $items[$i->id] = ($items[$i->id] ?? 0) + 1;
            }
        };
        $cap = $h < 2 ? 3 : ($h < 8 ? 4 : 5);
        $rolls = min(6, 1 + (int) floor($h / 3));
        for ($i = 0; $i < $rolls; $i++) {
            if ($rng->int(1, 100) <= min(60, (int) round(30 * $boost))) {
                $add($this->gear($this->balance->rollDropRarity($cap), $c->level));
            }
            if ($rng->int(1, 100) <= 25) {
                $key = ($rng->int(1, 100) <= 60 ? 'potion_hp' : 'potion_energy').($c->level >= 30 && $rng->int(1, 100) <= 40 ? '_greater' : '');
                $add(Item::byKey($key));
            }
        }
        $gold = 0;
        if ($h >= 8) {
            if ($rng->int(1, 100) <= 8 + $m->pet_level) {
                $add(Item::byKey(config('game.crate_tiers.'.Balance::crateTierForLevel($c->level).'.key')));
            }
            if ($rng->int(1, 100) <= 30) {
                $gold = $rng->int(1, 3) * (int) ceil($h / 8);
            }
        }

        $xp = (int) round($m->minutes / 10 * config('game.pets.xp_per_10_minutes') * max(1, $c->level / 10));

        return ['silver' => $silver, 'gold' => $gold, 'pet_xp' => $xp, 'items' => $items];
    }

    /**
     * After a won hunt: the worn pet earns a share of the experience. Call
     * inside the character's lock. Returns [xp, levels gained, pet name, level] or null.
     *
     * @return array{0:int, 1:int, 2:string, 3:int}|null
     */
    public function fightXp(Character $c, int $huntXp): ?array
    {
        $row = EquippedItem::where('character_id', $c->id)->where('slot', Slot::Pet->value)->first();
        $gain = (int) round($huntXp * config('game.pets.fight_xp_pct') / 100);
        if (! $row || $gain <= 0) {
            return null;
        }
        [$level, $xp, $gained] = self::addXp((int) $row->pet_level, (int) $row->pet_xp, $gain, (int) $c->level);
        $row->update(['pet_level' => $level, 'pet_xp' => $xp]);
        $c->unsetRelation('equipped');

        return [$gain, $gained, $row->item->name, $level];
    }

    /** A gear drop of $rarity (or the nearest below) around $level. */
    private function gear(int $rarity, int $level): ?Item
    {
        $slots = [Slot::Weapon->value, Slot::Shield->value, Slot::Armour->value, Slot::Pet->value, Slot::Trinket->value];
        for ($r = $rarity; $r >= 1; $r--) {
            $item = Item::where('source', 'drop')->where('rarity', $r)->whereIn('slot', $slots)->whereBetween('level_req', [max(0, $level - 8), $level + 3])->inRandomOrder()->first()
                ?? Item::where('source', 'drop')->where('rarity', $r)->whereIn('slot', $slots)->where('level_req', '<=', $level + 3)->orderByDesc('level_req')->first();
            if ($item) {
                return $item;
            }
        }

        return null;
    }

    /** Whether the copy taken next would be a bound one (bound copies go first). */
    private function boundCopy(Character $c, Item $pet): bool
    {
        return (int) InventoryItem::where('character_id', $c->id)->where('item_id', $pet->id)->where('plus', $pet->plus)
            ->where('pet_level', $pet->petLevel)->where('pet_xp', $pet->petXp)->value('bound_quantity') > 0;
    }
}
