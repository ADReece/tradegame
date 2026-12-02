<?php

namespace App\Services\Game;

use App\Game\Mention;
use App\Enums\Slot;
use App\Game\Balance;
use App\Game\GameException;
use App\Models\Character;
use App\Models\EquippedItem;
use App\Models\InventoryItem;
use App\Models\Item;
use App\Models\User;

/**
 * The workshop: upgrade gear from +1 to +15 with gold. Each attempt costs
 * gold equal to the level you're aiming for and may succeed, succeed
 * dramatically (+2), fail, or (from +10) fail and knock the item down a level.
 * Upgraded copies are bound to their owner.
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
            ->filter(fn (InventoryItem $r) => $r->item->useActionEnum() === \App\Enums\UseAction::Wear && $r->item->slotEnum()->isWearable())
            ->sortBy(fn (InventoryItem $r) => sprintf('%d-%02d-%s-%02d', 9 - $r->item->rarity, 99 - $r->plus, $r->item->name, 99 - $r->pet_level))
            ->map(fn (InventoryItem $r) => ['where' => 'bags', 'slot' => null, 'quantity' => (int) $r->quantity] + $this->option($r->item->withPlus((int) $r->plus)->withPet((int) $r->pet_level, (int) $r->pet_xp)))
            ->values()->all();

        return ['gold' => (int) $c->gold, 'max_plus' => config('game.workshop.max_plus'), 'items' => array_merge($worn, $bags)];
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
            'pet_level' => $item->isPet() ? $item->petLevel : null,
            'pet_xp' => $item->isPet() ? $item->petXp : null,
            'maxed' => $item->plus >= $max,
            'cost' => $item->plus >= $max ? null : $this->cost($next),
            'odds' => $item->plus >= $max ? null : $this->odds($item->plus),
            'next' => ['plus' => $next, 'atk' => $after->stat('atk'), 'def' => $after->stat('def'), 'hp' => $after->stat('hp'), 'effect_lines' => $after->effectLines()],
        ];
    }

    public function cost(int $target): int
    {
        return $target * config('game.workshop.gold_per_level');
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
     * or a copy in your bags ($itemId at $plus).
     *
     * @return array{outcome:string, from:int, to:int, gold:int, item:Item}
     */
    public function upgrade(Character $character, ?string $slot, ?int $itemId, int $plus = 0, int $petLevel = 1, int $petXp = 0): array
    {
        $r = $this->characters->locked($character, function (Character $c) use ($slot, $itemId, $plus, $petLevel, $petXp) {
            if ($slot !== null) {
                $position = Slot::gearPositions()[$slot] ?? throw new GameException('Unknown gear slot.');
                $row = EquippedItem::where('character_id', $c->id)->where('slot', $position)->lockForUpdate()->first() ?? throw new GameException('Nothing is equipped there.');
                $item = $row->item->withPet((int) $row->pet_level, (int) $row->pet_xp);
                $from = (int) $row->plus;
            } else {
                $item = Item::find($itemId)?->withPet($petLevel, $petXp) ?? throw new GameException('Unknown item.');
                if (! $this->inventory->has($c, $item->id, 1, $plus, $item->petLevel, $item->petXp)) {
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
            $cost = $this->cost($from + 1);
            if ($c->gold < $cost) {
                throw new GameException("Upgrading to +".($from + 1)." costs $cost gold. You have {$c->gold}.");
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
                    $wasBound = (int) InventoryItem::where('character_id', $c->id)->where('item_id', $item->id)->where('plus', $from)->where('pet_level', $item->petLevel)->where('pet_xp', $item->petXp)->value('bound_quantity') > 0;
                    $this->inventory->take($c, $item->id, 1, plus: $from, petLevel: $item->petLevel, petXp: $item->petXp);
                    $this->inventory->give($c, $item->id, 1, bound: $wasBound, plus: $to, petLevel: $item->petLevel, petXp: $item->petXp);
                }
            }
            $c->save();

            return ['outcome' => $outcome, 'from' => $from, 'to' => $to, 'gold' => $cost, 'item' => $item->withPlus($to)];
        });

        if ($r['to'] > $r['from'] && $r['to'] >= config('game.workshop.announce_from')) {
            $user = User::find($character->user_id);
            // Linked as the upgraded copy, so the tooltip shows its +N stats.
            [$who, $what] = [Mention::player($user), Mention::item($r['item'])];
            $this->chat->system(($r['outcome'] === 'great' ? '💥' : '🔨')." {$who} upgraded their {$what}".($r['outcome'] === 'great' ? ' in one dramatic strike!' : '!'), links: [$who, $what]);
        }

        return $r;
    }
}
