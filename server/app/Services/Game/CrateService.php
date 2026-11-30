<?php

namespace App\Services\Game;

use App\Enums\Slot;
use App\Game\Balance;
use App\Game\GameException;
use App\Models\Character;
use App\Models\CrateOpening;
use App\Models\Item;
use Illuminate\Support\Collection;

/** Crates (need a Cache Key), pity, odds and the dust forge. */
class CrateService
{
    public function __construct(
        private readonly Balance $balance,
        private readonly CharacterService $characters,
        private readonly InventoryService $inventory,
    ) {}

    public function pool(int $tier, ?int $rarity = null): Collection
    {
        return Item::where('source', 'crate')->whereIn('slot', [Slot::Pet->value, Slot::Trinket->value])
            ->whereNotNull('crate_tier')->where('crate_tier', '<=', $tier)
            ->when($rarity !== null, fn ($q) => $q->where('rarity', $rarity))
            ->orderByDesc('rarity')->orderBy('slot')->orderBy('name')->get();
    }

    /** Crate tiers with their odds and contents, for display before opening. */
    public function tiers(): array
    {
        $out = [];
        foreach (config('game.crate_tiers') as $tier => $def) {
            $out[] = ['tier' => $tier, 'crate' => Item::byKey($def['key']), 'odds' => $def['odds'], 'contents' => $this->pool($tier)];
        }

        return $out;
    }

    public function open(Character $c, Item $crate): array
    {
        $tier = $crate->crateTier() ?? throw new GameException('That is not a crate.');
        $keyId = Item::idByKey('key_cache');

        return $this->characters->locked($c, function (Character $c) use ($crate, $tier, $keyId) {
            if (! $this->inventory->has($c, $crate->id)) {
                throw new GameException('You do not have that crate.');
            }
            if (! $this->inventory->has($c, $keyId)) {
                throw new GameException('You need a Cache Key to open a crate. Keys are sold in the shop for gold.');
            }
            $rarity = $this->balance->rollCrateRarity($tier, $c->crate_pity);
            $pool = collect();
            for ($r = $rarity; $r >= 2 && $pool->isEmpty(); $r--) {
                $pool = $this->pool($tier, $r);
            }
            if ($pool->isEmpty()) {
                throw new GameException('The crate is empty. Tell the game master.');
            }
            $won = $this->balance->rng()->pick($pool->all());

            $this->inventory->take($c, $crate->id);
            $this->inventory->take($c, $keyId);
            $this->inventory->give($c, $won->id);
            $c->crate_pity = $won->rarity >= 5 ? 0 : $c->crate_pity + 1;
            $c->save();
            CrateOpening::create(['character_id' => $c->id, 'crate_item_id' => $crate->id, 'item_id' => $won->id, 'rarity' => $won->rarity]);

            // A reel for clients to animate: filler weighted like real odds, the prize at a fixed index.
            $all = $this->pool($tier);
            $reel = [];
            for ($i = 0; $i < 60; $i++) {
                $r = $this->balance->rollCrateRarity($tier, 0);
                $candidates = $all->where('rarity', $r);
                $reel[] = $this->balance->rng()->pick(($candidates->isEmpty() ? $all : $candidates)->all());
            }
            $index = 52;
            $reel[$index] = $won;

            return ['item' => $won, 'reel' => $reel, 'index' => $index, 'pity' => $c->crate_pity, 'pity_max' => config('game.pity_threshold')];
        });
    }

    public function forgePool(): Collection
    {
        return $this->pool(4)->where('rarity', '>=', 5)->values();
    }

    public function forge(Character $c, Item $item): Item
    {
        $cost = config("game.forge_cost.{$item->rarity}");
        if (! $cost || $item->source !== 'crate' || $item->crate_tier === null) {
            throw new GameException('That cannot be forged.');
        }

        return $this->characters->locked($c, function (Character $c) use ($item, $cost) {
            if ($c->dust < $cost) {
                throw new GameException('You need '.number_format($cost).' dust (you have '.number_format($c->dust).').');
            }
            $c->dust -= $cost;
            $c->save();
            $this->inventory->give($c, $item->id);

            return $item;
        });
    }

    public function recentBigPulls(int $limit = 12): Collection
    {
        return CrateOpening::with(['item', 'character.user'])->where('rarity', '>=', 5)->latest('id')->limit($limit)->get();
    }
}
