<?php

namespace App\Services\Game;

use App\Game\GameException;
use App\Models\AdminAction;
use App\Models\Character;
use App\Models\ExchangeFill;
use App\Models\ExchangeOrder;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Dedicated non-PvP Exchange Brokers making an intelligent market on the gold
 * exchange, so gold stays consistently supplied and appreciates steadily as
 * the silver economy grows.
 *
 * All gold injection and market-making silver stay inside the broker accounts
 * (exchange-broker-1..N), which are unattackable and hidden from Blood Ranks,
 * so wandering bots never accumulate pillageable millions of silver.
 *
 * Fair price tracks an economy-backed fundamental (starting at gold_price,
 * appreciating growth_pct_per_day, blended with circulating silver-per-gold)
 * scaled by broker scarcity ((float_gold / broker_gold) ^ scarcity), with
 * smooth per-tick step limits and passive multi-tier ask/bid ladders.
 */
class MarketService
{
    private const FAIR_KEY = 'exchange.fair_price';

    public function __construct(
        private readonly ExchangeService $exchange,
        private readonly ChatService $chat,
        private readonly CharacterService $characters,
    ) {}

    /** One minute of exchange broker trading. Returns what happened, for logs and tests. */
    public function tick(): array
    {
        $cfg = config('game.bots.market');
        if (! $cfg['enabled']) {
            return ['makers' => 0, 'takers' => 0, 'fair' => null, 'minted' => 0, 'strike' => false];
        }
        $brokers = $this->ensureBrokers((int) ($cfg['brokers'] ?? 4));
        $mint = $this->mint($brokers, $cfg);
        $fair = $this->drift($mint['strike']);
        $this->ensureBrokerSilver($brokers, $fair, $cfg);
        $done = ['makers' => 0, 'takers' => 0, 'fair' => $fair] + $mint;

        $this->exchange->quietly(function () use ($brokers, $cfg, $fair, &$done) {
            $makers = $brokers->take((int) $cfg['makers'])->values();
            foreach ($makers as $i => $bot) {
                try {
                    $done['makers'] += $this->quote($bot, $fair, $cfg, $i) ? 1 : 0;
                } catch (GameException) {
                    // Out of room or funds: this broker sits this minute out.
                }
            }
            $takers = random_int($cfg['takers'][0], $cfg['takers'][1]);
            foreach ($brokers->shuffle()->take($takers) as $bot) {
                try {
                    $done['takers'] += $this->take($bot, $fair, $cfg) ? 1 : 0;
                } catch (GameException) {
                    // Out of room or funds: skip.
                }
            }
        });

        return $done;
    }

    /** Dedicated non-PvP exchange broker characters. */
    public static function brokers()
    {
        return Character::whereHas('user', fn ($q) => $q->exchangeBroker());
    }

    /** Ensures at least $count dedicated exchange broker characters exist. */
    public function ensureBrokers(?int $count = null): Collection
    {
        $count = max(1, $count ?? (int) config('game.bots.market.brokers', 4));
        $existing = self::brokers()->orderBy('id')->get();
        if ($existing->count() >= $count) {
            return $existing->take($count)->values();
        }
        $seedSilver = (int) config('game.bots.market.broker_seed_silver', 500_000);
        for ($i = 1; $i <= $count; $i++) {
            $name = User::EXCHANGE_BROKER_PREFIX.$i;
            $user = User::firstOrCreate(
                ['name' => $name],
                ['password' => Str::random(40), 'is_bot' => true],
            );
            if (! $user->character()->exists()) {
                $c = $this->characters->createFor($user);
                // Brokers hold only treasury funds managed by MarketService.
                $c->forceFill(['gold' => 0, 'silver' => $seedSilver])->save();
            }
        }

        return self::brokers()->orderBy('id')->limit($count)->get();
    }

    /** Gold the exchange brokers hold, counting what's on sale in their orders. */
    public static function botGold(): int
    {
        $ids = self::brokers()->pluck('id');
        if ($ids->isEmpty()) {
            return 0;
        }

        return (int) Character::whereIn('id', $ids)->sum('gold')
            + (int) ExchangeOrder::whereIn('character_id', $ids)->where('status', 'open')->where('side', 'sell')->sum('remaining');
    }

    /** How full the exchange brokers' float is, for the exchange page. */
    public static function supply(): array
    {
        $float = (int) config('game.bots.market.float_gold');
        $held = self::botGold();

        return ['bot_gold' => $held, 'float' => $float, 'pct' => $float > 0 ? (int) round(min(999, $held * 100 / $float)) : null];
    }

    /** Current fair price of 1 gold in silver (used by wandering bots too). */
    public function fairPrice(): int
    {
        $cached = Cache::get(self::FAIR_KEY);

        return max(1, (int) round($cached !== null ? (float) $cached : $this->fundamental()));
    }

    /**
     * Baseline gold price before scarcity: starts at gold_price, appreciates
     * steadily each day (growth_pct_per_day), and blends in circulating
     * silver-per-gold purchasing power so gold never stays artificially cheap
     * while the server's silver supply grows.
     */
    public function fundamental(): float
    {
        $cfg = config('game.bots.market');
        $base = (float) config('game.bots.gold_price');
        $days = $this->economyAgeDays();
        $growth = (float) ($cfg['growth_pct_per_day'] ?? 0);
        $grown = $base * (1 + $growth / 100) ** $days;

        $weight = (float) ($cfg['silver_ratio_weight'] ?? 0);
        if ($weight <= 0) {
            return $grown;
        }
        $circulatingSilver = (int) Character::whereHas('user', fn ($q) => $q->notExchangeBroker())->sum('silver')
            + (int) ExchangeOrder::where('status', 'open')
                ->where('side', 'buy')
                ->whereHas('character.user', fn ($q) => $q->notExchangeBroker())
                ->selectRaw('COALESCE(SUM(remaining * price), 0) as s')
                ->value('s');
        $totalGold = (int) Character::sum('gold')
            + (int) ExchangeOrder::where('status', 'open')->where('side', 'sell')->sum('remaining');
        if ($circulatingSilver <= 0 || $totalGold <= 0) {
            return $grown;
        }
        $silverPerGold = $circulatingSilver / $totalGold;
        $implied = max($grown, $base * sqrt(max(1.0, $silverPerGold / max(1.0, $base))));

        return $grown * (1 - $weight) + $implied * $weight;
    }

    /** Days elapsed since the last game wipe (or first trade if never wiped). */
    private function economyAgeDays(): float
    {
        $since = AdminAction::where('action', 'wipe')->latest('id')->value('created_at')
            ?? ExchangeFill::min('created_at');
        if (! $since) {
            return 0.0;
        }

        return max(0.0, Carbon::parse($since)->diffInSeconds(now(), false) / 86400);
    }

    /**
     * Tops the brokers' float back up: a steady share of the shortfall each
     * minute so gold stays circulating, plus an occasional gentler gold strike
     * if supply runs very low. Minted gold goes only to non-PvP brokers.
     */
    private function mint(Collection $brokers, array $cfg): array
    {
        $float = (int) ($cfg['float_gold'] ?? 0);
        if ($float <= 0 || $brokers->isEmpty()) {
            return ['minted' => 0, 'strike' => false];
        }
        $short = $float - self::botGold();
        if ($short <= 0) {
            return ['minted' => 0, 'strike' => false];
        }
        $gold = (int) ceil($short * $cfg['refill_pct'] / 100);
        $strike = $short > $float * (100 - $cfg['strike_below_pct']) / 100 && random_int(1, 1000) <= $cfg['strike_per_mille'];
        if ($strike) {
            $gold = min($short, $gold + (int) round($float * random_int($cfg['strike_pct'][0], $cfg['strike_pct'][1]) / 100));
        }
        $each = intdiv($gold, $brokers->count());
        $extra = $gold % $brokers->count();
        foreach ($brokers->values() as $i => $bot) {
            if ($n = $each + ($i < $extra ? 1 : 0)) {
                Character::whereKey($bot->id)->increment('gold', $n);
            }
        }
        if ($strike) {
            $this->chat->system('⛏ A rich new gold seam has been struck! Merchants are bringing '.number_format($gold).' gold to the exchange.');
        }

        return ['minted' => $gold, 'strike' => $strike];
    }

    /** Keeps broker silver topped up enough to maintain buy-side liquidity when players sell gold. */
    private function ensureBrokerSilver(Collection $brokers, int $fair, array $cfg): void
    {
        $need = (int) $cfg['silver_reserve'] + $fair * (int) $cfg['quote_gold'][1] * 2;
        foreach ($brokers as $bot) {
            Character::whereKey($bot->id)->where('silver', '<', $need)->update(['silver' => $need]);
        }
    }

    /**
     * The fair price, moved on by one minute. Tracks the economy-backed
     * fundamental and recent trade anchor scaled by broker gold scarcity,
     * with smooth per-tick step limits and a dynamic band (never pinned to a
     * static ceiling).
     */
    public function drift(bool $strike = false): int
    {
        $cfg = config('game.bots.market');
        $fundamental = $this->fundamental();
        $anchor = $this->anchor($fundamental);
        $target = max($fundamental * 0.75, $anchor * $this->scarcity());
        $prev = (float) Cache::get(self::FAIR_KEY, $this->mid() ?? $target);
        $fair = $prev * (1 + $this->gauss() * $cfg['volatility_pct'] / 100);
        $fair += ($target - $fair) * ($strike ? 0.35 : $cfg['reversion']);
        if (random_int(1, 1000) <= $cfg['jump_per_mille']) {
            $fair *= 1 + (random_int(0, 1) ? 1 : -1) * random_int($cfg['jump_pct'][0], $cfg['jump_pct'][1]) / 100;
        }
        $maxStep = $strike ? 0.15 : ((float) ($cfg['max_step_pct'] ?? 1.5)) / 100;
        if ($maxStep > 0 && $prev > 0 && (float) $cfg['reversion'] < 1.0) {
            $fair = max($prev * (1 - $maxStep), min($prev * (1 + $maxStep), $fair));
        }
        $band = (float) $cfg['band_pct'] / 100;
        $maxPrice = (int) config('game.exchange.max_price', 1_000_000);
        $maxAskPct = max(array_map('floatval', $cfg['ask_ladder_pct'] ?? [10]));
        $maxFair = max(1.0, floor($maxPrice / (1 + $maxAskPct / 100)));
        $floor = min($maxFair, max(1.0, max($fundamental, $anchor) * (1 - $band)));
        $ceiling = min($maxFair, max($fundamental, $anchor) * (1 + $band));
        $fair = max($floor, min($ceiling, $fair));
        Cache::put(self::FAIR_KEY, $fair, now()->addDay());

        return max(1, (int) round($fair));
    }

    /** How much dearer gold is while brokers are short of it: (float / held) ^ scarcity, kept between 0.75 and 2.5. */
    private function scarcity(): float
    {
        $cfg = config('game.bots.market');
        $float = (int) ($cfg['float_gold'] ?? 0);
        if ($float <= 0) {
            return 1.0;
        }

        return max(0.75, min(2.5, ($float / max(1, self::botGold())) ** $cfg['scarcity']));
    }

    /** Economy-backed anchor: blends fundamental value with the week's median trade. */
    private function anchor(float $fundamental): float
    {
        $prices = ExchangeFill::where('created_at', '>', now()->subWeek())->latest('id')->limit(200)->pluck('price')->sort()->values();

        return $prices->isEmpty() ? $fundamental : ($fundamental * 0.6 + $prices[intdiv($prices->count(), 2)] * 0.4);
    }

    private function mid(): ?float
    {
        $book = $this->exchange->book(1);
        $bid = $book['bids'][0]['price'] ?? null;
        $ask = $book['asks'][0]['price'] ?? null;

        return $bid && $ask ? ($bid + $ask) / 2 : null;
    }

    /**
     * A market-making broker: cancels stale or off-fair quotes, then places
     * passive resting bid and ask orders at its assigned ladder tier so the
     * book always carries ascending sell supply without dumping into bids.
     */
    private function quote(Character $bot, int $fair, array $cfg, int $tierIndex = 0): bool
    {
        $reprice = ((float) ($cfg['reprice_pct'] ?? 4)) / 100;
        $staleBefore = now()->subMinutes($cfg['quote_minutes']);
        $openOrders = ExchangeOrder::where('character_id', $bot->id)->where('status', 'open')->get();
        foreach ($openOrders as $old) {
            $stale = $old->created_at->lt($staleBefore);
            $offPrice = $old->side === 'sell'
                ? ($old->price < $fair || $old->price > $fair * (1 + max(0.15, $reprice * 3)))
                : ($old->price > $fair || $old->price < $fair * (1 - max(0.15, $reprice * 3)));
            if ($stale || $offPrice) {
                $this->exchange->cancel($bot, $old);
            }
        }
        // Keep per-side caps (half of max_open_orders each) so resting bids can never crowd out replacement asks.
        $perSide = max(1, intdiv((int) config('game.exchange.max_open_orders'), 2));
        foreach (['buy', 'sell'] as $side) {
            $excess = ExchangeOrder::where('character_id', $bot->id)
                ->where('status', 'open')
                ->where('side', $side)
                ->orderBy('id')
                ->get();
            if ($excess->count() > $perSide) {
                foreach ($excess->take($excess->count() - $perSide) as $old) {
                    $this->exchange->cancel($bot, $old);
                }
            }
        }
        $openBids = ExchangeOrder::where('character_id', $bot->id)->where('status', 'open')->where('side', 'buy')->count();
        $openAsks = ExchangeOrder::where('character_id', $bot->id)->where('status', 'open')->where('side', 'sell')->count();
        if ($openBids >= $perSide && $openAsks >= $perSide) {
            return false;
        }
        $bot->refresh();
        $book = $this->exchange->book(1);
        $bestBid = $book['bids'][0]['price'] ?? null;
        $bestAsk = $book['asks'][0]['price'] ?? null;

        $askTiers = $cfg['ask_ladder_pct'] ?? [1, 3, 6, 10];
        $bidTiers = $cfg['bid_ladder_pct'] ?? [1, 3, 6];
        $askPct = (float) $askTiers[$tierIndex % count($askTiers)];
        $bidPct = (float) $bidTiers[$tierIndex % count($bidTiers)];

        // Passive ladder: never dump asks below the best bid or cross bids over the best ask.
        $bid = max(1, (int) floor($fair * (1 - $bidPct / 100)));
        if ($bestAsk !== null && $bid >= $bestAsk) {
            $bid = max(1, $bestAsk - 1);
        }
        $maxPrice = (int) config('game.exchange.max_price', 1_000_000);
        $ask = min($maxPrice, max($bid + 1, (int) ceil($fair * (1 + $askPct / 100))));
        if ($bestBid !== null && $ask <= $bestBid) {
            $ask = min($maxPrice, $bestBid + 1);
        }

        $did = false;
        $qty = random_int($cfg['quote_gold'][0], $cfg['quote_gold'][1]);
        if ($openBids < $perSide && $bid >= ExchangeService::minBuyPrice() && ($bestAsk === null || $bid < $bestAsk) && $bot->silver - $bid * $qty >= $cfg['silver_reserve']) {
            $this->exchange->place($bot, 'buy', $bid, $qty);
            $did = true;
        }
        $qty = min(random_int($cfg['quote_gold'][0], $cfg['quote_gold'][1]), (int) $bot->gold - $cfg['gold_reserve']);
        if ($openAsks < $perSide && ($bestBid === null || $ask > $bestBid) && $qty >= 1) {
            $this->exchange->place($bot->refresh(), 'sell', $ask, $qty);
            $did = true;
        }

        return $did;
    }

    /**
     * A taker broker: buys from the cheapest seller or sells to the best buyer
     * within take_within_pct of fair price, leaning toward buying when the
     * market sits under fair value.
     */
    private function take(Character $bot, int $fair, array $cfg): bool
    {
        $bot->refresh();
        // Only consider quotes belonging to other characters so a broker never crosses its own orders.
        $top = function (string $side) use ($bot): ?array {
            $price = ExchangeOrder::where('status', 'open')
                ->where('side', $side)
                ->where('character_id', '<>', $bot->id)
                ->orderBy('price', $side === 'sell' ? 'asc' : 'desc')
                ->value('price');
            if ($price === null) {
                return null;
            }
            $gold = (int) ExchangeOrder::where('status', 'open')
                ->where('side', $side)
                ->where('character_id', '<>', $bot->id)
                ->where('price', $price)
                ->sum('remaining');

            return $gold > 0 ? ['price' => (int) $price, 'gold' => $gold] : null;
        };
        $ask = $top('sell');
        $bid = $top('buy');
        $mid = $ask && $bid ? ($ask['price'] + $bid['price']) / 2 : ($ask['price'] ?? $bid['price'] ?? $fair);
        // 50/50 at fair, up to 90/10 when the market is 5% or more off it.
        $lean = max(-0.4, min(0.4, ($fair - $mid) / max(1, $mid) * 8));
        $buy = random_int(1, 1000) <= (int) round((0.5 + $lean) * 1000);
        $limit = $cfg['take_within_pct'] / 100;
        $want = random_int($cfg['take_gold'][0], $cfg['take_gold'][1]);
        if ($buy && $ask && $ask['price'] <= $fair * (1 + $limit)) {
            $limitPrice = max($ask['price'], ExchangeService::minBuyPrice());
            $qty = min($want, $ask['gold'], intdiv(max(0, (int) $bot->silver - $cfg['silver_reserve']), $limitPrice));
            if ($qty >= 1) {
                $this->exchange->place($bot, 'buy', $limitPrice, $qty);

                return true;
            }
        }
        if (! $buy && $bid && $bid['price'] >= $fair * (1 - $limit)) {
            $qty = min($want, $bid['gold'], (int) $bot->gold - $cfg['gold_reserve']);
            if ($qty >= 1) {
                $this->exchange->place($bot, 'sell', $bid['price'], $qty);

                return true;
            }
        }

        return false;
    }

    /** A standard normal random number (Box-Muller). */
    private function gauss(): float
    {
        $u = random_int(1, PHP_INT_MAX) / PHP_INT_MAX;
        $v = random_int(0, PHP_INT_MAX) / PHP_INT_MAX;

        return sqrt(-2 * log($u)) * cos(2 * M_PI * $v);
    }
}
