<?php

namespace App\Services\Game;

use App\Enums\Slot;
use App\Game\Balance;
use App\Game\BattleLog;
use App\Game\GameException;
use App\Http\Resources\ItemResource;
use App\Models\Character;
use App\Models\CharacterBuff;
use App\Models\InventoryItem;
use App\Models\Item;

/**
 * Alchemy: herbs and other reagents (from pet missions and expeditions) are
 * brewed into elixirs, and drinking an elixir gives its effects for a while.
 * The reagents, recipes and rules live in config game.alchemy.
 */
class AlchemyService
{
    public function __construct(
        private readonly Balance $balance,
        private readonly CharacterService $characters,
        private readonly InventoryService $inventory,
    ) {}

    /** The reagent tier a character of $level gathers (1, 2 or 3). */
    public static function tierFor(int $level): int
    {
        $tier = 1;
        foreach (config('game.alchemy.tier_levels') as $t => $min) {
            if ($level >= $min) {
                $tier = max($tier, (int) $t);
            }
        }

        return $tier;
    }

    /**
     * One find: a rarity by config game.alchemy.gather_weights (Rare and better
     * multiplied by $rareBoost), then a reagent of that rarity (or the nearest
     * below) that a character of $level finds on this kind of trip.
     *
     * @param  bool  $expedition  expedition-only reagents count (and min_minutes is checked against $minutes)
     */
    public function gather(int $level, bool $expedition, int $minutes = 0, float $rareBoost = 1.0, ?int $maxRarity = null): ?string
    {
        $tier = self::tierFor($level);
        $eligible = array_filter(config('game.alchemy.reagents'), fn (array $r) => $r['tier'] <= $tier
            && ($expedition || empty($r['expedition_only']))
            && $minutes >= ($r['min_minutes'] ?? 0)
            && ($maxRarity === null || $r['rarity'] <= $maxRarity));
        if (! $eligible) {
            return null;
        }
        $weights = [];
        foreach (config('game.alchemy.gather_weights') as $rarity => $w) {
            if (in_array($rarity, array_column($eligible, 'rarity'), true)) {
                $weights[$rarity] = $w * ($rarity >= 3 ? $rareBoost : 1);
            }
        }
        $roll = $this->balance->rng()->float() * array_sum($weights);
        $rarity = array_key_first($weights);
        foreach ($weights as $r => $w) {
            if (($roll -= $w) < 0) {
                $rarity = $r;
                break;
            }
        }
        $keys = array_keys(array_filter($eligible, fn (array $r) => $r['rarity'] === $rarity));

        return $this->balance->rng()->pick($keys);
    }

    /**
     * Herbs a pet brings home on a mission of $minutes: per roll, a chance of
     * a few common herbs for its owner's level (never the expedition-only ones).
     *
     * @return array<int,int> item id => quantity
     */
    public function petFinds(int $level, int $rolls): array
    {
        $out = [];
        $rng = $this->balance->rng();
        [$min, $max] = config('game.alchemy.pet_gather_qty');
        for ($i = 0; $i < $rolls; $i++) {
            if ($rng->int(1, 100) > config('game.alchemy.pet_gather_pct')) {
                continue;
            }
            if ($key = $this->gather($level, false, maxRarity: config('game.alchemy.pet_max_rarity'))) {
                $id = Item::idByKey($key);
                $out[$id] = ($out[$id] ?? 0) + $rng->int($min, $max);
            }
        }

        return $out;
    }

    /** Recipes, what you hold of each reagent, and the elixirs at work. */
    public function view(Character $c): array
    {
        $c = $c->fresh();
        $held = InventoryItem::where('character_id', $c->id)->whereIn('item_id', Item::where('slot', Slot::Reagent->value)->pluck('id'))
            ->groupBy('item_id')->selectRaw('item_id, SUM(quantity) as qty')->pluck('qty', 'item_id')->map(fn ($q) => (int) $q);
        $reagents = Item::where('slot', Slot::Reagent->value)->orderBy('rarity')->orderBy('name')->get();
        $byKey = $reagents->keyBy('key');
        $elixirs = Item::whereIn('key', array_keys(config('game.alchemy.recipes')))->get()->keyBy('key');

        $recipes = [];
        foreach (config('game.alchemy.recipes') as $key => $r) {
            $needs = [];
            foreach ($r['reagents'] as $rk => $qty) {
                $item = $byKey[$rk] ?? null;
                $needs[] = ['item' => $item ? new ItemResource($item) : null, 'key' => $rk, 'quantity' => $qty, 'held' => $item ? ($held[$item->id] ?? 0) : 0];
            }
            $max = min(array_map(fn ($n) => intdiv($n['held'], max(1, $n['quantity'])), $needs) ?: [0]);
            if ($r['silver'] > 0) {
                $max = min($max, intdiv((int) $c->silver, $r['silver']));
            }
            $recipes[] = [
                'key' => $key,
                'item' => isset($elixirs[$key]) ? new ItemResource($elixirs[$key]) : null,
                'level' => $r['level'],
                'silver' => $r['silver'],
                'minutes' => $r['minutes'],
                'reagents' => $needs,
                'locked' => $c->level < $r['level'],
                'can_brew' => $c->level >= $r['level'] ? $max : 0,
                'held' => isset($elixirs[$key]) ? (int) InventoryItem::where('character_id', $c->id)->where('item_id', $elixirs[$key]->id)->sum('quantity') : 0,
            ];
        }

        return [
            'recipes' => $recipes,
            'reagents' => $reagents->map(fn (Item $i) => [
                'item' => new ItemResource($i), 'held' => $held[$i->id] ?? 0,
                'tier' => config("game.alchemy.reagents.{$i->key}.tier"),
                'expedition_only' => (bool) config("game.alchemy.reagents.{$i->key}.expedition_only", false),
                'min_minutes' => config("game.alchemy.reagents.{$i->key}.min_minutes"),
            ])->values(),
            'buffs' => $this->buffsOf($c),
            'max_active' => config('game.alchemy.max_active'),
            'tier' => self::tierFor((int) $c->level),
            'tier_levels' => config('game.alchemy.tier_levels'),
        ];
    }

    /** The elixirs at work on $c, soonest to wear off first. */
    public function buffsOf(Character $c): array
    {
        return CharacterBuff::with('item')->where('character_id', $c->id)->active()->orderBy('ends_at')->get()->map(fn (CharacterBuff $b) => [
            'item' => new ItemResource($b->item),
            'effects' => (object) $b->effects,
            'effect_lines' => array_map(fn ($k, $v) => sprintf(config("game.effects.$k"), $v), array_keys($b->effects), $b->effects),
            'ends_at' => $b->ends_at->toIso8601String(),
        ])->all();
    }

    /** Brews $qty of an elixir: takes the reagents and the silver, gives the elixirs. */
    public function brew(Character $character, string $key, int $qty, BattleLog $log): Item
    {
        $r = config("game.alchemy.recipes.$key") ?? throw new GameException('Unknown recipe.');
        if ($qty < 1 || $qty > 50) {
            throw new GameException('Brew between 1 and 50 at a time.');
        }

        return $this->characters->locked($character, function (Character $c) use ($key, $r, $qty, $log) {
            if ($c->level < $r['level']) {
                throw new GameException("You need to be level {$r['level']} to brew {$r['name']}.");
            }
            $elixir = Item::byKey($key) ?? throw new GameException('Unknown recipe.');
            $silver = $r['silver'] * $qty;
            if ($c->silver < $silver) {
                throw new GameException('You need '.number_format($silver).' silver to brew that.');
            }
            foreach ($r['reagents'] as $rk => $need) {
                $item = Item::byKey($rk) ?? throw new GameException('Unknown reagent.');
                if (! $this->inventory->has($c, $item->id, $need * $qty)) {
                    throw new GameException('You need '.($need * $qty)." {$item->name} for that.");
                }
            }
            foreach ($r['reagents'] as $rk => $need) {
                $this->inventory->take($c, Item::idByKey($rk), $need * $qty);
            }
            $c->silver -= $silver;
            $this->inventory->give($c, $elixir->id, $qty);
            $c->save();
            $log->add('brew', 'You brew '.($qty > 1 ? "{$qty}× " : '')."{$elixir->name}".($silver ? ' for '.number_format($silver).' silver' : '').'.', ['item_id' => $elixir->id, 'quantity' => $qty, 'silver' => $silver]);

            return $elixir;
        });
    }

    /**
     * Drinks an elixir (InventoryService::use calls this inside the lock):
     * its effects work for its minutes. The same elixir again restarts the
     * clock; a new one needs a free place (config game.alchemy.max_active).
     */
    public function drink(Character $c, Item $elixir, BattleLog $log): void
    {
        $buff = $elixir->buff() ?? throw new GameException('That is not an elixir.');
        $active = CharacterBuff::where('character_id', $c->id)->active()->lockForUpdate()->get();
        $max = (int) config('game.alchemy.max_active');
        if (! $active->contains('item_id', $elixir->id) && $active->count() >= $max) {
            throw new GameException("You already have $max elixirs at work. Wait for one to wear off.");
        }
        $this->inventory->take($c, $elixir->id);
        $ends = now()->addMinutes($buff['minutes']);
        CharacterBuff::updateOrCreate(['character_id' => $c->id, 'item_id' => $elixir->id], ['effects' => $buff['effects'], 'ends_at' => $ends]);
        $c->unsetRelation('buffs');
        $this->inventory->clampHp($c);
        $lines = array_map(fn ($k, $v) => sprintf(config("game.effects.$k"), $v), array_keys($buff['effects']), $buff['effects']);
        $log->add('elixir', "You drink {$elixir->name}: ".implode(', ', $lines).' for '.Item::minutesLabel($buff['minutes']).'.', ['item_id' => $elixir->id, 'ends_at' => $ends->toIso8601String()]);
    }

    /** Clears worn-off buffs (the hourly tidy-up). */
    public function prune(): int
    {
        return CharacterBuff::where('ends_at', '<', now()->subDay())->delete();
    }
}
