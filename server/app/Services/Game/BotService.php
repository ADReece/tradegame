<?php

namespace App\Services\Game;

use App\Enums\Slot;
use App\Enums\UseAction;
use App\Game\BattleLog;
use App\Game\GameException;
use App\Models\AttackLog;
use App\Models\Auction;
use App\Models\Character;
use App\Models\EquippedItem;
use App\Models\ExchangeFill;
use App\Models\ExchangeOrder;
use App\Models\InventoryItem;
use App\Models\Item;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Wandering bots that make the world feel alive. Each turn a bot heals,
 * hunts, wears any upgrades it found, sells what it doesn't need (to the
 * merchant or on the auction house), buys upgrades from the auction house,
 * trains, trades a little gold on the exchange, and picks a fight: revenge
 * first, otherwise someone at or a little above its level it can probably
 * beat, preferring real players. Tunable in config('game.bots').
 */
class BotService
{
    /** Bots never own anything rarer than this (3 = Rare). */
    public const MAX_RARITY = 3;

    private const NAMES = ['Catalonia', 'Estoran', 'Jiovitus', 'Retor', 'RetroBoi', 'IcedUp', 'Forthewin', 'Live2Win', 'PaulStanley', 'Itried', 'DropBass', 'Herewego', 'MagicMan', 'UniverseMan', 'Starfish', 'Grimble', 'Varka', 'Oswin', 'Tamsin', 'Brannoc', 'Ysolde', 'Quill', 'Marrow', 'Sable', 'Thistle'];

    /** Why steps were skipped in the last turn ("step: reason"), for debugging. */
    public array $skipped = [];

    public function __construct(
        private readonly CharacterService $characters,
        private readonly InventoryService $inventory,
        private readonly HuntService $hunts,
        private readonly PvpService $pvp,
        private readonly ShopService $shop,
        private readonly AuctionService $auctions,
        private readonly ExchangeService $exchange,
    ) {}

    /** @return list<string> names created */
    public function seed(int $count, int $min, int $max): array
    {
        $made = [];
        for ($i = 0; $i < $count; $i++) {
            $name = self::NAMES[array_rand(self::NAMES)].random_int(10, 999);
            if (User::where('name', $name)->exists()) {
                continue;
            }
            $user = User::create(['name' => $name, 'password' => Str::random(40), 'is_bot' => true]);
            $c = $this->characters->createFor($user);
            $level = random_int($min, $max);
            $c->fill([
                'level' => $level,
                'atk' => random_int(max(1, (int) ($level * 0.6)), $level + 1),
                'def' => random_int(max(1, (int) ($level * 0.6)), $level + 1),
                'max_hp' => 100 + 10 * random_int(0, $level),
                'silver' => random_int(50 * $level, 400 * $level),
                'last_seen_at' => now(),
            ])->save();
            $this->characters->locked($c, function (Character $c) {
                $this->equipRandomGear($c);
                $c->hp = $c->effectiveMaxHp();
                $c->save();
            });
            $made[] = "$name (level $level)";
        }

        return $made;
    }

    /**
     * Dresses a bot in random gear it can wear, never above Rare: always a
     * weapon, shield and armour; usually a pet and a trinket or two. Each
     * piece is a random rarity (mostly Common) from roughly the bot's tier.
     */
    public function equipRandomGear(Character $c): void
    {
        $slots = [[Slot::Weapon, 100, null], [Slot::Shield, 100, null], [Slot::Armour, 100, null], [Slot::Pet, 70, null], [Slot::Trinket, 60, 'trinket'], [Slot::Trinket, 40, 'trinket2']];
        foreach ($slots as [$slot, $chance, $position]) {
            if (random_int(1, 100) > $chance) {
                continue;
            }
            $roll = random_int(1, 100);
            $rarity = min(self::MAX_RARITY, $roll <= 45 ? 1 : ($roll <= 80 ? 2 : 3));
            $cap = match ($slot->requirement()) {
                'atk' => $c->atk,
                'def' => $c->def,
                default => $c->level,
            };
            $pick = fn (int $r, int $floor) => Item::where('slot', $slot->value)->whereIn('source', ['drop', 'crate'])->where('rarity', $r)
                ->whereBetween('level_req', [$floor, $cap])->inRandomOrder()->first();
            $item = null;
            // Something from about their tier first, then anything they can wear, stepping down in rarity.
            for ($r = $rarity; $r >= 1 && ! $item; $r--) {
                $item = $pick($r, max(0, $cap - 15)) ?? $pick($r, 0);
            }
            if (! $item) {
                continue;
            }
            $this->inventory->give($c, $item->id);
            try {
                $this->inventory->equip($c, $item, 0, $position);
            } catch (GameException) {
                $this->inventory->take($c, $item->id);
            }
        }
    }

    /** A batch of random bots each take a turn. Returns how many acted. */
    public function act(?int $count = null): int
    {
        $count ??= config('game.bots.per_tick');
        $isBot = fn ($q) => $q->where('is_bot', true)->where('name', '<>', 'discord-bot');
        // Bots with a score to settle go first, then a random handful.
        $wronged = AttackLog::whereNull('revenged_at')->where('revenge_until', '>', now())
            ->whereIn('defender_id', Character::whereHas('user', $isBot)->select('id'))->distinct()->limit($count)->pluck('defender_id');
        $ids = $wronged->merge(Character::whereHas('user', $isBot)->whereNotIn('id', $wronged)->inRandomOrder()->limit(max(0, $count - $wronged->count()))->pluck('id'));
        foreach ($ids as $id) {
            try {
                $this->turn(Character::findOrFail($id));
            } catch (\Throwable $e) {
                report($e); // one bot's bad turn mustn't stop the rest
            }
        }

        return $ids->count();
    }

    /**
     * One bot's turn. Every step is optional: anything the game refuses is
     * skipped. Returns what it did, for logs and tests.
     *
     * @return list<string>
     */
    public function turn(Character $bot): array
    {
        $cfg = config('game.bots');
        $did = [];
        $this->skipped = [];
        $step = function (string $what, callable $fn) use (&$did) {
            try {
                if ($n = $fn()) {
                    $did[] = is_int($n) && $n > 1 ? "$what ×$n" : $what;
                }
            } catch (GameException $e) {
                $this->skipped[] = "$what: ".$e->getMessage();
            }
        };

        $step('healed', fn () => $this->heal($bot));
        for ($i = 0; $i < $cfg['hunts']; $i++) {
            $c = $bot->fresh();
            if ($c->hp < $c->effectiveMaxHp() * 0.4) {
                $step('healed', fn () => $this->heal($bot));
                if ($bot->fresh()->hp < $c->effectiveMaxHp() * 0.4) {
                    break;
                }
            }
            $won = false;
            $step('hunted', function () use ($bot, &$won) {
                $won = $this->hunts->hunt($bot->fresh())['outcome'] === 'win';

                return true;
            });
            if (! $won) {
                break;
            }
        }
        $step('equipped', fn () => $this->equipUpgrades($bot));
        $step('bought at auction', fn () => $this->buyFromAuction($bot));
        $step('equipped', fn () => $this->equipUpgrades($bot));
        $step('sold', fn () => $this->sellJunk($bot));
        $step('trained', fn () => $this->train($bot));
        $step('restocked', fn () => $this->restock($bot));
        $step('traded gold', fn () => $this->tradeGold($bot));
        $step('attacked', fn () => $this->fight($bot));

        return $did;
    }

    /** How good a piece of gear is: stats, with bonus effects counting a little. */
    public static function score(?Item $item): float
    {
        if (! $item) {
            return 0;
        }
        $fx = array_sum(array_map('intval', $item->gearEffects()));

        return $item->stat('atk') + $item->stat('def') + $item->stat('hp') / 4 + $fx * 2;
    }

    /** Drinks health potions while below 60%. Returns how many. */
    private function heal(Character $bot): int
    {
        return $this->characters->locked($bot, function (Character $c) {
            $this->characters->regen($c);
            $n = 0;
            while ($c->hp < $c->effectiveMaxHp() * 0.6 && $n < 5) {
                $row = $c->inventory()->with('item')->get()->first(fn (InventoryItem $r) => str_starts_with((string) $r->item->key, 'potion_hp'));
                if (! $row) {
                    break;
                }
                $this->inventory->use($c, $row->item, new BattleLog);
                $n++;
            }

            return $n;
        });
    }

    /** Wears anything better than what's worn (both trinket slots). Returns how many pieces. */
    private function equipUpgrades(Character $bot): int
    {
        return $this->characters->locked($bot, function (Character $c) {
            $n = 0;
            for ($pass = 0; $pass < 6; $pass++) {
                $c->unsetRelation('equipped');
                $gear = $c->gear();
                $best = null;
                foreach ($c->inventory()->with('item')->get() as $r) {
                    $item = $r->item->withPlus((int) $r->plus)->withPet((int) $r->pet_level, (int) $r->pet_xp);
                    if ($item->useActionEnum() !== UseAction::Wear || ! $item->slotEnum()->isWearable() || $item->rarity > self::MAX_RARITY || ! $c->meetsRequirement($item)) {
                        continue;
                    }
                    // Trinkets replace the weaker of the two worn.
                    $positions = $item->slotEnum() === Slot::Trinket ? [Slot::Trinket->value => 'trinket', Slot::TRINKET_2 => 'trinket2'] : [$item->slot => null];
                    foreach ($positions as $pos => $name) {
                        $gain = self::score($item) - self::score($gear[$pos] ?? null);
                        if ($gain > 0.5 && (! $best || $gain > $best[0])) {
                            $best = [$gain, $item, $name];
                        }
                    }
                }
                if (! $best) {
                    break;
                }
                [, $item, $name] = $best;
                $this->inventory->equip($c, $item, $item->plus, $name, $item->petLevel, $item->petXp);
                $n++;
            }

            return $n;
        });
    }

    /**
     * Gets rid of spare gear and crates: some go on the auction house at a
     * mark-up, the rest to the merchant. Returns how many lots.
     */
    private function sellJunk(Character $bot): int
    {
        $cfg = config('game.bots');
        $c = $bot->fresh();
        $listings = Auction::open()->where('seller_id', $c->id)->count();
        $botListings = Auction::open()->whereIn('seller_id', Character::whereHas('user', fn ($q) => $q->where('is_bot', true))->select('id'))->count();
        $n = 0;
        foreach ($c->inventory()->with('item')->get() as $r) {
            $item = $r->item;
            $free = (int) $r->quantity - (int) $r->bound_quantity;
            $spare = $free > 0 && ($item->slotEnum()->isWearable() || $item->slotEnum() === Slot::Crate);
            if (! $spare || ! $item->sellValue() || $r->plus > 0) {
                continue;
            }
            if ($item->isPet()) {
                // Spare pets go straight to the merchant, copy by copy.
                $this->shop->sellToMerchant($c, $item, $free, 0, (int) $r->pet_level, (int) $r->pet_xp);
                $n++;
                $c->refresh();
                continue;
            }
            $start = max(2, (int) round($item->sellValue() * $free * random_int(200, 300) / 100));
            $buyout = (int) round($start * random_int(140, 180) / 100);
            $fee = (int) ceil($buyout * config('game.auction.fee_pct'));
            if ($listings < $cfg['max_listings'] && $botListings < $cfg['max_listings_total'] && $c->silver >= $fee && random_int(1, 100) <= $cfg['auction_pct']) {
                $this->auctions->post($c, $item, $free, $start, $buyout, 24);
                $listings++;
                $botListings++;
            } else {
                $this->shop->sellToMerchant($c, $item, $free);
            }
            $n++;
            $c->refresh();
        }

        return $n;
    }

    /** Buys one cheap upgrade it can wear from the auction house. */
    private function buyFromAuction(Character $bot): bool
    {
        if (random_int(1, 100) > config('game.bots.buy_auction_pct')) {
            return false;
        }
        $c = $bot->fresh(['equipped.item']);
        $gear = $c->gear();
        $budget = (int) floor($c->silver * 0.4);
        $lots = Auction::open()->with('item')->where('seller_id', '<>', $c->id)->where('quantity', 1)->where('buyout', '<=', $budget)
            ->whereHas('item', fn ($q) => $q->where('rarity', '<=', self::MAX_RARITY)->where('use_action', UseAction::Wear->value))
            ->orderBy('buyout')->limit(40)->get();
        foreach ($lots as $a) {
            $item = $a->item->withPlus((int) $a->plus)->withPet((int) $a->pet_level, (int) $a->pet_xp);
            if (! $c->meetsRequirement($item) || $a->buyout > max(50, ($item->sellValue() ?? 0) * 8)) {
                continue;
            }
            $worn = $item->slotEnum() === Slot::Trinket
                ? min(self::score($gear[Slot::Trinket->value] ?? null), self::score($gear[Slot::TRINKET_2] ?? null))
                : self::score($gear[$item->slot] ?? null);
            if (self::score($item) > $worn + 0.5) {
                $this->auctions->buyout($c, $a);

                return true;
            }
        }

        return false;
    }

    /** Spends spare silver training attack and defence, keeping a reserve. Returns how many points. */
    private function train(Character $bot): int
    {
        $n = 0;
        for ($i = 0; $i < 5; $i++) {
            $c = $bot->fresh();
            $stat = $c->atk <= $c->def ? 'atk' : 'def';
            if ($c->{$stat} + 1 > \App\Game\Balance::trainCap($stat, $c->level)) {
                $stat = $stat === 'atk' ? 'def' : 'atk';
                if ($c->{$stat} + 1 > \App\Game\Balance::trainCap($stat, $c->level)) {
                    break;
                }
            }
            if (\App\Game\Balance::trainCost($stat, (int) $c->{$stat}) > $c->silver - 150 * $c->level) {
                break;
            }
            $this->characters->train($c, $stat);
            $n++;
        }

        return $n;
    }

    /** Keeps a few health potions, bought only at the normal daily price. */
    private function restock(Character $bot): bool
    {
        $c = $bot->fresh();
        $have = (int) InventoryItem::where('character_id', $c->id)->whereIn('item_id', Item::whereIn('key', ['potion_hp', 'potion_hp_greater'])->select('id'))->sum('quantity');
        $price = config('game.merchant.potion_hp');
        if ($have >= 2 || ShopService::potionsToday($c) >= 20 || $c->silver < $price * 10) {
            return false;
        }
        $this->shop->buyWithSilver($c, 'potion_hp', 3);

        return true;
    }

    /**
     * A little gold trading near the market price: sells a few gold above it,
     * or bids a little below. Old unfilled orders are cancelled first.
     */
    private function tradeGold(Character $bot): bool
    {
        $cfg = config('game.bots');
        $c = $bot->fresh();
        foreach (ExchangeOrder::where('character_id', $c->id)->where('status', 'open')->where('created_at', '<', now()->subDay())->get() as $old) {
            $this->exchange->cancel($c, $old);
            $c->refresh();
        }
        if (random_int(1, 100) > $cfg['exchange_pct'] || ExchangeOrder::where('character_id', $c->id)->where('status', 'open')->count() >= $cfg['max_orders']) {
            return false;
        }
        $ref = self::goldPrice();
        if ($c->gold >= 10 && random_int(0, 1)) {
            $qty = random_int(3, min(25, intdiv((int) $c->gold, 2)));
            $this->exchange->place($c, 'sell', max(1, (int) round($ref * random_int(105, 125) / 100)), $qty);

            return true;
        }
        $price = max(1, (int) round($ref * random_int(80, 98) / 100));
        $qty = min(random_int(2, 10), intdiv((int) floor($c->silver * 0.3), $price));
        if ($qty < 1) {
            return false;
        }
        $this->exchange->place($c, 'buy', $price, $qty);

        return true;
    }

    /** Typical silver price of a gold lately: the median of recent trades, or a default. */
    public static function goldPrice(): int
    {
        $prices = ExchangeFill::where('created_at', '>', now()->subWeek())->latest('id')->limit(25)->pluck('price')->sort()->values();

        return $prices->isEmpty() ? (int) config('game.bots.gold_price') : (int) $prices[intdiv($prices->count(), 2)];
    }

    /**
     * Picks a fight: revenge on whoever attacked it first; otherwise someone
     * at or up to five levels above it, preferring real players, whom it
     * has a fair chance of beating.
     */
    private function fight(Character $bot): bool
    {
        $cfg = config('game.bots');
        $c = $bot->fresh();
        $revenge = AttackLog::where('defender_id', $c->id)->whereNull('revenged_at')->where('revenge_until', '>', now())->latest('id')->first();
        if ($revenge && ($target = Character::find($revenge->attacker_id)) && $this->pvp->cannotAttack($c, $target) === null) {
            $this->pvp->attack($c, $target);

            return true;
        }
        if (random_int(1, 100) > $cfg['attack_pct']) {
            return false;
        }
        $near = Character::with('user')->whereKeyNot($c->id)->whereBetween('level', [$c->level, $c->level + 5])
            ->where(fn ($q) => $q->whereNull('shield_until')->orWhere('shield_until', '<', now()))->inRandomOrder()->limit(30)->get();
        $players = $near->filter(fn (Character $t) => ! $t->user->is_bot);
        $pool = $players->isNotEmpty() && random_int(1, 100) <= $cfg['player_target_pct'] ? $players : $near;
        $best = null;
        foreach ($pool->take(3) as $t) {
            if ($this->pvp->cannotAttack($c, $t) !== null) {
                continue;
            }
            $win = $this->pvp->preview($c, $t)['odds']['win'];
            if ($win >= $cfg['min_win_pct'] && (! $best || $win > $best[0])) {
                $best = [$win, $t];
            }
        }
        if (! $best) {
            return false;
        }
        $this->pvp->attack($c->fresh(), $best[1]->fresh());

        return true;
    }
}
