<?php

namespace App\Services\Game;

use App\Game\Mention;
use App\Enums\Slot;
use App\Game\Balance;
use App\Game\GameException;
use App\Models\Character;
use App\Models\CrateOpening;
use App\Models\LootDrop;
use App\Models\Item;
use Illuminate\Support\Collection;

/** Crates (need a Cache Key), pity, odds and the dust forge. */
class CrateService
{
    public function __construct(
        private readonly Balance $balance,
        private readonly CharacterService $characters,
        private readonly InventoryService $inventory,
        private readonly ChatService $chat,
    ) {}

    public function pool(int $tier, ?int $rarity = null): Collection
    {
        return Item::where('source', 'crate')->whereIn('slot', [Slot::Pet->value, Slot::Trinket->value])
            ->whereNotNull('crate_tier')->where('crate_tier', '<=', $tier)
            ->when($rarity !== null, fn ($q) => $q->where('rarity', $rarity))
            ->orderByDesc('rarity')->orderBy('slot')->orderBy('name')->get();
    }

    /**
     * Crate tiers with their odds and contents, for display before opening, as
     * a player of $level would see them: rarities above their cap fold into it.
     */
    public function tiers(int $level = PHP_INT_MAX): array
    {
        $cap = Balance::maxRarityForLevel($level);
        $tiers = config('game.crate_tiers');
        $all = $this->pool(max(array_keys($tiers)))->where('rarity', '<=', $cap);
        $crates = Item::whereIn('key', array_column($tiers, 'key'))->get()->keyBy('key');
        $out = [];
        foreach ($tiers as $tier => $def) {
            $odds = [];
            foreach ($def['odds'] as $r => $pct) {
                $odds[min($r, $cap)] = round(($odds[min($r, $cap)] ?? 0) + $pct, 2);
            }
            $contents = $all->where('crate_tier', '<=', $tier)->values();
            $out[] = ['tier' => $tier, 'crate' => $crates[$def['key']] ?? null, 'odds' => $odds, 'contents' => $contents];
        }

        return $out;
    }

    /** Most crates that can be opened in one go. */
    public const MAX_OPEN = 50;

    /**
     * Opens $quantity crates of one kind, one after another (pity updates
     * between each). Returns every prize, the best one, and a reel that
     * lands on the best prize for clients to animate.
     */
    public function open(Character $c, Item $crate, int $quantity = 1): array
    {
        $tier = $crate->crateTier() ?? throw new GameException('That is not a crate.');
        $keyId = Item::idByKey('key_cache');
        $quantity = max(1, min(self::MAX_OPEN, $quantity));

        $result = $this->characters->locked($c, function (Character $c) use ($crate, $tier, $keyId, $quantity) {
            $crates = $c->quantityOf($crate->id);
            $keys = $c->quantityOf($keyId);
            if ($crates < 1) {
                throw new GameException('You do not have that crate.');
            }
            if ($keys < 1) {
                throw new GameException('You need a Cache Key to open a crate. Keys are sold in the shop for gold.');
            }
            if ($quantity > min($crates, $keys)) {
                throw new GameException('You can open at most '.min($crates, $keys)." (you have $crates ".($crates === 1 ? 'crate' : 'crates')." and $keys ".($keys === 1 ? 'key' : 'keys').').');
            }

            $prizes = [];
            for ($n = 0; $n < $quantity; $n++) {
                // Epics and up only for players of their minimum level (config game.rarity_min_level);
                // pity only counts once Legendaries can be won.
                $pityActive = Balance::maxRarityForLevel((int) $c->level) >= 5;
                $rarity = Balance::capRarity($this->balance->rollCrateRarity($tier, $pityActive ? $c->crate_pity : 0), (int) $c->level);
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
                if ($pityActive) {
                    $c->crate_pity = $won->rarity >= 5 ? 0 : $c->crate_pity + 1;
                }
                CrateOpening::create(['character_id' => $c->id, 'crate_item_id' => $crate->id, 'item_id' => $won->id, 'rarity' => $won->rarity]);
                $prizes[] = $won;
            }
            $c->save();

            // The reel lands on the best prize: filler weighted like the real
            // odds, never showing a rarity the opener can't win yet.
            $best = collect($prizes)->sortByDesc('rarity')->first();
            $cap = Balance::maxRarityForLevel((int) $c->level);
            $all = $this->pool($tier)->where('rarity', '<=', $cap)->values();
            $all = $all->isEmpty() ? $this->pool($tier) : $all;
            $reel = [];
            for ($i = 0; $i < 60; $i++) {
                $r = Balance::capRarity($this->balance->rollCrateRarity($tier, 0), (int) $c->level);
                $candidates = $all->where('rarity', $r);
                $reel[] = $this->balance->rng()->pick(($candidates->isEmpty() ? $all : $candidates)->all());
            }
            $index = 52;
            $reel[$index] = $best;

            return [
                'item' => $best, 'items' => $prizes, 'reel' => $reel, 'index' => $index,
                'pity' => $c->crate_pity, 'pity_max' => config('game.pity_threshold'),
                'crates_left' => $crates - $quantity, 'keys_left' => $keys - $quantity,
            ];
        });
        $this->announce($c, $crate, $result['items']);

        return $result;
    }

    /** Legendary and better pulls are announced in world chat, linking the item. */
    private function announce(Character $c, Item $crate, array $prizes): void
    {
        $c->loadMissing('user');
        foreach (collect($prizes)->where('rarity', '>=', config('game.announce_crate_rarity'))->sortByDesc('rarity')->take(3) as $item) {
            $rarity = $item->rarityEnum()->label();
            $mark = $item->rarity >= 6 ? '🌟' : '✨';
            $this->chat->system("{$mark} {$c->name()} pulled {$this->article($rarity)} {$rarity} {$item->name} from {$this->article($crate->name)} {$crate->name}!", links: [Mention::player($c), Mention::item($item), Mention::item($crate)]);
        }
    }

    public static function article(string $word): string
    {
        return in_array(strtolower($word[0]), ['a', 'e', 'i', 'o', 'u'], true) ? 'an' : 'a';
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

    /**
     * The showcase: Legendary and better crate pulls, and Rare and better gear
     * looted from creatures, newest first.
     *
     * @return Collection<int, array{player: ?string, item: Item, from: ?string, looted: bool, at: ?string}>
     */
    public function recentBigPulls(int $limit = 12): Collection
    {
        $crates = CrateOpening::with(['item', 'character.user'])->where('rarity', '>=', 5)->latest('id')->limit($limit)->get()
            ->map(fn (CrateOpening $o) => ['player' => $o->character?->name(), 'item' => $o->item, 'from' => null, 'looted' => false, 'at' => $o->created_at]);
        $drops = LootDrop::with(['item', 'enemy', 'character.user'])->where('rarity', '>=', config('game.loot_log_rarity'))->latest('id')->limit($limit)->get()
            ->map(fn (LootDrop $d) => ['player' => $d->character?->name(), 'item' => $d->item, 'from' => $d->enemy?->name, 'looted' => true, 'at' => $d->created_at]);

        return $crates->concat($drops)->sortByDesc(fn ($p) => $p['at']?->getTimestamp() ?? 0)->take($limit)
            ->map(fn ($p) => ['at' => $p['at']?->toIso8601String()] + $p)->values();
    }
}
