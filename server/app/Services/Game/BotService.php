<?php

namespace App\Services\Game;

use App\Enums\Slot;
use App\Enums\UseAction;
use App\Game\BattleLog;
use App\Game\GameException;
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
 * Wandering bots that make the world feel alive. They play like players do,
 * each action only when it makes sense: claim the daily reward, collect and
 * send pets on missions, heal, hunt while they have the energy (drinking an
 * energy potion now and then), answer calls for help and join their party's
 * fights, strike a live raid or the world boss, open crates they have keys
 * for, wear upgrades, upgrade gear and pets in the workshop with spare gold,
 * sell what they don't need (merchant or auction house), buy upgrades at
 * auction, train, restock potions, trade gold, accept party invites, and pick
 * a fight with someone within a few levels of them
 * they can probably beat (and counter attacks when they can), preferring real players. Tunable in config('game.bots').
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
        private readonly CrateService $crates,
        private readonly PetService $pets,
        private readonly RaidService $raids,
        private readonly PartyService $parties,
        private readonly WorkshopService $workshop,
        private readonly ParcelService $parcels,
        private readonly MarketService $market,
    ) {}

    /**
     * Keeps the low-level brackets stocked with bots wherever real players are
     * active, so new players always have someone their level to fight.
     *
     * @return array<string, int> bots made per bracket ("1-5" => 3)
     */
    public function topUp(): array
    {
        $cfg = config('game.bots.topup');
        $since = now()->subHours($cfg['active_hours']);
        $level = fn (bool $bot) => Character::whereHas('user', fn ($q) => $q->where('is_bot', $bot)->notExchangeBroker())
            ->where('level', '<=', $cfg['max_level'])->toBase();
        $players = $level(false)->where('last_seen_at', '>=', $since)->pluck('level');
        $bots = $level(true)->pluck('level');
        $bracket = fn (int $l) => intdiv($l - 1, $cfg['bracket']);
        $made = [];
        foreach ($players->map($bracket)->unique() as $b) {
            $have = $bots->filter(fn ($l) => $bracket((int) $l) === $b)->count();
            $need = min($cfg['per_run'], $cfg['min'] - $have);
            if ($need > 0) {
                $lo = $b * $cfg['bracket'] + 1;
                $hi = min($cfg['max_level'], $lo + $cfg['bracket'] - 1);
                $made["$lo-$hi"] = count($this->seed($need, $lo, $hi));
            }
        }

        return $made;
    }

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
        $isBot = fn ($q) => $q->where('is_bot', true)->where('name', '<>', 'discord-bot')->notExchangeBroker();
        $ids = Character::whereHas('user', $isBot)->inRandomOrder()->limit($count)->pluck('id');
        foreach ($ids as $id) {
            try {
                $did = $this->turn(Character::findOrFail($id));
                // Kept a week for the admin Bots page.
                \App\Models\BotTurn::create(['character_id' => $id, 'actions' => $did, 'skipped' => $this->skipped ?: null, 'created_at' => now()]);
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

        $step('claimed daily', fn () => $bot->fresh()->dailyAvailable() && $this->characters->claimDaily($bot->fresh()));
        $step('accepted party invite', fn () => $this->acceptInvite($bot));
        $step('collected pets', fn () => count($this->pets->collect($bot->fresh())));
        $step('collected notifications', fn () => $this->parcels->collectAll($bot->fresh()));
        $step('healed', fn () => $this->heal($bot));
        $step('drank energy', fn () => $this->energise($bot));
        $step('helped in a fight', fn () => $this->help($bot));
        $step('struck a boss', fn () => $this->raid($bot));
        // Hunt while there's energy for it (up to `hunts` fights), stopping after a loss.
        for ($i = 0; $i < $cfg['hunts']; $i++) {
            $c = $bot->fresh();
            $this->characters->regen($c);
            if ($c->energy < $this->hunts->energyCosts($c)['fight']) {
                break;
            }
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
        $step('opened crates', fn () => $this->openCrates($bot));
        $step('equipped', fn () => $this->equipUpgrades($bot));
        $step('bought at auction', fn () => $this->buyFromAuction($bot));
        $step('equipped', fn () => $this->equipUpgrades($bot));
        // Missions pick from spare pets, so they go before the merchant sale.
        $step('sent a pet on a mission', fn () => $this->sendPet($bot));
        $step('sold', fn () => $this->sellJunk($bot));
        $step('trained', fn () => $this->train($bot));
        $step('upgraded gear', fn () => $this->upgradeGear($bot));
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
                    $item = $r->item->copyFrom($r);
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
                $this->inventory->equip($c, $item, $item->plus, $name, $item->petLevel, $item->petXp, $item->suffix);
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
                $this->auctions->post($c, $item, $free, $start, $buyout, 24, suffix: (string) $r->suffix);
                $listings++;
                $botListings++;
            } else {
                $this->shop->sellToMerchant($c, $item, $free, 0, suffix: (string) $r->suffix);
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
            $item = $a->item->copyFrom($a);
            if (! $c->meetsRequirement($item) || $a->buyout > max(50, ($item->sellValue() ?? 0) * 8)) {
                continue;
            }
            $worn = $item->slotEnum() === Slot::Trinket
                ? min(self::score($gear[Slot::Trinket->value] ?? null), self::score($gear[Slot::TRINKET_2] ?? null))
                : self::score($gear[$item->slot] ?? null);
            if (self::score($item) > $worn + 0.5) {
                $this->auctions->buyout($c, $a);
                $this->parcels->collectAll($c);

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
     * Gold trading on the exchange, when it makes sense:
     * - short of gold for the workshop or its pet but rich in silver: buys
     *   gold, taking the cheapest asks up to a little over the market price;
     * - rich in gold but short of silver (for potions and training): sells
     *   some, to the best bids down to a little under the market price;
     * - otherwise, now and then, a small order near the market price.
     * Old unfilled orders are cancelled first.
     */
    private function tradeGold(Character $bot): bool
    {
        $cfg = config('game.bots');
        $c = $bot->fresh(['equipped.item']);
        $ref = $this->market->fairPrice();
        foreach (ExchangeOrder::where('character_id', $c->id)->where('status', 'open')->get() as $old) {
            $stale = $old->created_at->lt(now()->subMinutes(30));
            $offPrice = ($old->side === 'sell' && ($old->price < $ref * 0.90 || $old->price > $ref * 1.25))
                || ($old->side === 'buy' && ($old->price > $ref * 1.15 || $old->price < $ref * 0.80));
            if ($stale || $offPrice) {
                $this->exchange->cancel($c, $old);
                $c->refresh();
            }
        }
        if (ExchangeOrder::where('character_id', $c->id)->where('status', 'open')->count() >= $cfg['max_orders']) {
            return false;
        }
        // Gold it would like for its next workshop attempts and pet level.
        $wantGold = 4 * (int) ($c->equipped->min('plus') + 1) + ($c->equipped->first(fn (EquippedItem $e) => $e->item->isPet())?->pet_level ?? 0) + 10;
        // Silver it would like for potions and training.
        $wantSilver = 10 * (int) config('game.merchant.potion_hp') + 50 * $c->level;

        $minBuy = ExchangeService::minBuyPrice();
        $ask = ExchangeOrder::where('side', 'sell')->where('status', 'open')->where('character_id', '<>', $c->id)->min('price');
        $bid = ExchangeOrder::where('side', 'buy')->where('status', 'open')->where('character_id', '<>', $c->id)->max('price');
        $ask = $ask !== null ? (int) $ask : null;
        $bid = $bid !== null ? (int) $bid : null;

        // Surplus-gold bots also take healthy bids half the time even when holding silver,
        // keeping active two-way volume instead of letting silverCap force one-sided buying.
        $silverCap = $wantSilver + 20 * $ref;
        if ($c->gold > $wantGold * 5 && $bid !== null && $bid >= $ref * 0.92 && ($c->silver <= $silverCap || random_int(0, 1) === 1)) {
            $qty = min(25, max(1, intdiv((int) $c->gold - $wantGold * 3, 4)));
            $this->exchange->place($c, 'sell', max(1, $bid), $qty);

            return true;
        }
        // Convert excess silver into gold so wandering bots don't hoard pillageable silver.
        if ($c->silver > $silverCap) {
            $price = max($minBuy, $ask !== null && $ask <= $ref * 1.20 ? $ask : (int) round($ref * random_int(96, 100) / 100));
            $qty = min(25, intdiv((int) $c->silver - $wantSilver, max(1, $price)));
            if ($qty >= 1) {
                $this->exchange->place($c, 'buy', max(1, $price), $qty);

                return true;
            }
        }
        if ($c->gold < $wantGold && $c->silver > $wantSilver + 3 * $ref) {
            $price = max($minBuy, $ask !== null && $ask <= $ref * 1.15 ? $ask : (int) round($ref * random_int(95, 99) / 100));
            $qty = min($wantGold - (int) $c->gold, intdiv((int) $c->silver - $wantSilver, max(1, $price)));
            if ($qty >= 1) {
                $this->exchange->place($c, 'buy', max(1, $price), $qty);

                return true;
            }
        }
        if ($c->gold > $wantGold * 3 && $c->silver < $wantSilver) {
            $price = $bid !== null && $bid >= $ref * 0.92 ? $bid : (int) round($ref * random_int(100, 105) / 100);
            $qty = min((int) $c->gold - $wantGold * 2, (int) ceil(($wantSilver - $c->silver) / max(1, $price)) + 2);
            if ($qty >= 1) {
                $this->exchange->place($c, 'sell', max(1, $price), $qty);

                return true;
            }
        }
        if (random_int(1, 100) > $cfg['exchange_pct']) {
            return false;
        }
        // Small background order anchored closely to fair price, mixing takers and tight makers.
        if ($c->gold > $wantGold + 3 && random_int(0, 1)) {
            $qty = random_int(1, min(15, max(1, intdiv((int) $c->gold - $wantGold, 2))));
            $price = ($bid !== null && $bid >= $ref * 0.95 && random_int(0, 1))
                ? $bid
                : (int) round($ref * random_int(101, 106) / 100);
            $this->exchange->place($c, 'sell', max(1, $price), $qty);

            return true;
        }
        $price = max($minBuy, ($ask !== null && $ask <= $ref * 1.08 && random_int(0, 1))
            ? $ask
            : (int) round($ref * random_int(94, 99) / 100));
        $qty = min(random_int(2, 10), intdiv((int) floor(max(0, $c->silver - $wantSilver) * 0.3), max(1, $price)));
        if ($qty < 1) {
            return false;
        }
        $this->exchange->place($c, 'buy', max(1, $price), $qty);

        return true;
    }

    /** Current fair silver price of 1 gold, unified with MarketService. */
    public static function goldPrice(): int
    {
        return app(MarketService::class)->fairPrice();
    }

    /** A player (or bot) invited this bot to their party: it joins if it isn't in one. */
    private function acceptInvite(Character $bot): bool
    {
        $c = $bot->fresh();
        $invite = \App\Models\PartyInvite::where('character_id', $c->id)->where('created_at', '>', now()->subHours(config('game.party.invite_hours')))->latest('id')->first();
        if (! $invite || $c->party_id) {
            return false;
        }
        $this->parties->accept($c, $invite->id);

        return true;
    }

    /** Out of energy for a fight, with an energy potion in the bags: sometimes drinks one. */
    private function energise(Character $bot): bool
    {
        $c = $bot->fresh();
        $this->characters->regen($c);
        if ($c->energy >= $this->hunts->energyCosts($c)['fight'] || random_int(1, 100) > config('game.bots.energy_potion_pct')) {
            return false;
        }
        $row = $c->inventory()->with('item')->get()->sortBy(fn (InventoryItem $r) => $r->item->key === 'potion_energy' ? 0 : 1)
            ->first(fn (InventoryItem $r) => str_starts_with((string) $r->item->key, 'potion_energy'));
        if (! $row) {
            return false;
        }
        $this->characters->locked($c, fn (Character $l) => $this->inventory->use($l, $row->item, new BattleLog));

        return true;
    }

    /**
     * Joins a party-mate's fight or answers a call for help, when the odds
     * with everyone together look fair, and strikes once.
     */
    private function help(Character $bot): bool
    {
        $c = $bot->fresh();
        if ($c->encounter_id || $c->hp < $c->effectiveMaxHp() * 0.5 || random_int(1, 100) > config('game.bots.help_pct')) {
            return false;
        }
        $this->characters->regen($c);
        if ($c->energy < $this->hunts->energyCosts($c)['fight']) {
            return false;
        }
        $open = collect($this->hunts->joinable($c))->filter(fn ($e) => abs(($e['enemy']['level'] ?? $c->level) - $c->level) <= 8)->sortByDesc('party')->first();
        if (! $open) {
            return false;
        }
        $view = $this->hunts->join($c, $open['id']);
        // The odds already count everyone else in the fight.
        if (($view['odds']['win'] ?? 0) < config('game.bots.min_win_pct')) {
            $this->hunts->flee($c->fresh());

            return false;
        }
        $r = $this->hunts->fight($c->fresh());
        if ($r['outcome'] === 'draw') {
            $this->hunts->flee($c->fresh()); // leave it to the others
        }

        return true;
    }

    /** Strikes its tier's live raid (usually) or the world boss (sometimes), with energy and health to spare. */
    private function raid(Character $bot): bool
    {
        $c = $bot->fresh();
        $this->characters->regen($c);
        $cost = config('game.energy.raid');
        if ($c->energy < $cost || $c->hp < $c->effectiveMaxHp() * 0.5) {
            return false;
        }
        $tier = RaidService::tierFor((int) $c->level);
        $event = $this->raids->activeEvents()->first(fn ($r) => (int) $r->tier === $tier);
        $target = $event && random_int(1, 100) <= config('game.bots.raid_pct') ? $event
            : (random_int(1, 100) <= config('game.bots.world_boss_pct') ? $this->raids->world() : null);
        if (! $target || ! $target->isActive()) {
            return false;
        }
        if (! $target->isEvent() && $c->level > RaidService::worldMaxLevel($target)) {
            return false; // left to those it suits
        }
        $this->raids->strike($c, $target);

        return true;
    }

    /** Opens crates it has keys for (a few at a time). */
    private function openCrates(Character $bot): int
    {
        $c = $bot->fresh();
        $keys = $c->quantityOf(Item::idByKey('key_cache'));
        $n = 0;
        foreach ($c->inventory()->with('item')->get() as $r) {
            if ($keys <= 0 || $n >= 3) {
                break;
            }
            if ($r->item->slotEnum() !== Slot::Crate) {
                continue;
            }
            $open = min((int) $r->quantity, $keys, 3 - $n);
            $this->crates->open($c->fresh(), $r->item, $open);
            $keys -= $open;
            $n += $open;
        }

        return $n;
    }

    /**
     * With plenty of spare gold, one workshop attempt on its least upgraded
     * worn piece, only while a failure can't knock it down a level.
     */
    private function upgradeGear(Character $bot): bool
    {
        $c = $bot->fresh(['equipped.item']);
        if (random_int(1, 100) > config('game.bots.workshop_pct')) {
            return false;
        }
        $safe = config('game.workshop.drop_from') - 1;
        $pick = collect(\App\Enums\Slot::gearPositions())->map(fn ($pos, $name) => [$name, $c->equipped->firstWhere('slot', $pos)])
            ->filter(fn ($x) => $x[1] && $x[1]->plus < $safe)->sortBy(fn ($x) => $x[1]->plus)->first();
        if (! $pick || $c->gold < $this->workshop->cost($pick[1]->plus + 1) * 4) {
            return false;
        }
        $this->workshop->upgrade($c, $pick[0], null);

        return true;
    }

    /** Sends a spare pet from its bags on a mission when a slot is free. */
    private function sendPet(Character $bot): bool
    {
        $c = $bot->fresh();
        if (random_int(1, 100) > config('game.bots.pet_mission_pct')
            || \App\Models\PetMission::where('character_id', $c->id)->where('status', 'away')->count() >= config('game.pets.max_missions')) {
            return false;
        }
        $row = $c->inventory()->with('item')->get()->first(fn (InventoryItem $r) => $r->item->isPet() && $r->pet_level <= $c->level);
        if (! $row) {
            return false;
        }
        $minutes = collect(config('game.pets.mission_minutes'))->random();
        $this->pets->send($c, $row->item_id, (int) $row->plus, (int) $row->pet_level, (int) $row->pet_xp, $minutes);

        return true;
    }

    /**
     * Picks a fight with someone within level_range levels of it, preferring
     * real players, whom it has a fair chance of beating.
     */
    private function fight(Character $bot): bool
    {
        $cfg = config('game.bots');
        $c = $bot->fresh();
        if (random_int(1, 100) > $cfg['attack_pct']) {
            return false;
        }
        $near = Character::with('user')->whereKeyNot($c->id)
            ->whereHas('user', fn ($q) => $q->notExchangeBroker())
            ->whereBetween('level', [$c->level - config('game.pvp.level_range'), $c->level + config('game.pvp.level_range')])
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
