<?php

namespace App\Services\Game;

use App\Game\GameException;
use App\Models\Character;
use App\Models\ExchangeFill;
use App\Models\ExchangeOrder;
use Illuminate\Support\Facades\Cache;

/**
 * Bots trading gold on the exchange, so it moves like a real market.
 *
 * A hidden "fair price" for gold drifts a little every minute (a random walk
 * pulled back toward a target, with the odd sudden jump). Each minute a few
 * bots act as market makers, quoting to buy a little under it and sell a
 * little over it, and a few act as traders, buying or selling at the best
 * price on offer: more often buying when gold looks cheap next to the fair
 * price, selling when it looks dear.
 *
 * The bots aim to hold a float of gold between them. When players buy it
 * up, gold gets scarce and the target price climbs, so cornering the market
 * costs more and more; meanwhile new gold trickles in to refill the float,
 * and when it runs very low a gold strike can bring in a lot at once. Either
 * way the price falls back, and whoever bought at the top is left holding
 * gold worth less. See config game.bots.market.
 */
class MarketService
{
    private const FAIR_KEY = 'exchange.fair_price';

    public function __construct(
        private readonly ExchangeService $exchange,
        private readonly ChatService $chat,
    ) {}

    /** One minute of bot trading. Returns what happened, for logs and tests. */
    public function tick(): array
    {
        $cfg = config('game.bots.market');
        if (! $cfg['enabled']) {
            return ['makers' => 0, 'takers' => 0, 'fair' => null, 'minted' => 0, 'strike' => false];
        }
        $bots = self::bots()->inRandomOrder()->limit($cfg['makers'] + $cfg['takers'][1])->get();
        $mint = $this->mint($bots->take($cfg['makers']), $cfg);
        $fair = $this->drift($mint['strike']);
        $done = ['makers' => 0, 'takers' => 0, 'fair' => $fair] + $mint;

        $this->exchange->quietly(function () use ($bots, $cfg, $fair, &$done) {
            $takers = random_int($cfg['takers'][0], $cfg['takers'][1]);
            foreach ($bots->values() as $i => $bot) {
                try {
                    if ($i < $cfg['makers']) {
                        $done['makers'] += $this->quote($bot, $fair, $cfg) ? 1 : 0;
                    } elseif ($i < $cfg['makers'] + $takers) {
                        $done['takers'] += $this->take($bot, $fair, $cfg) ? 1 : 0;
                    }
                } catch (GameException) {
                    // Out of room or funds: this bot sits this minute out.
                }
            }
        });

        return $done;
    }

    /** The bots that trade on the exchange. */
    private static function bots()
    {
        return Character::whereHas('user', fn ($q) => $q->where('is_bot', true)->where('name', '<>', 'discord-bot'));
    }

    /** Gold the bots hold, counting what's on sale in their orders. */
    public static function botGold(): int
    {
        $ids = self::bots()->pluck('id');

        return (int) Character::whereIn('id', $ids)->sum('gold')
            + (int) ExchangeOrder::whereIn('character_id', $ids)->where('status', 'open')->where('side', 'sell')->sum('remaining');
    }

    /** How full the bots' float is, for the exchange page. */
    public static function supply(): array
    {
        $float = (int) config('game.bots.market.float_gold');
        $held = self::botGold();

        return ['bot_gold' => $held, 'float' => $float, 'pct' => $float > 0 ? (int) round(min(999, $held * 100 / $float)) : null];
    }

    /**
     * Tops the float back up: a share of the shortfall each minute, and now
     * and then, when it has run very low, a gold strike that brings in a
     * big batch at once. New gold goes to this minute's market makers.
     */
    private function mint($makers, array $cfg): array
    {
        $float = (int) ($cfg['float_gold'] ?? 0);
        if ($float <= 0 || $makers->isEmpty()) {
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
        $each = intdiv($gold, $makers->count());
        $extra = $gold % $makers->count();
        foreach ($makers->values() as $i => $bot) {
            if ($n = $each + ($i < $extra ? 1 : 0)) {
                Character::whereKey($bot->id)->increment('gold', $n);
            }
        }
        if ($strike) {
            $this->chat->system('⛏ A rich new gold seam has been struck! Merchants are bringing '.number_format($gold).' gold to the exchange.');
        }

        return ['minted' => $gold, 'strike' => $strike];
    }

    /**
     * The fair price, moved on by one minute. It is pulled toward a target:
     * the normal price, raised while the bots' gold is scarce (lowered while
     * they hold more than their float). A gold strike snaps it most of the
     * way there at once.
     */
    public function drift(bool $strike = false): int
    {
        $cfg = config('game.bots.market');
        $target = $this->anchor() * $this->scarcity();
        $fair = (float) Cache::get(self::FAIR_KEY, $this->mid() ?? $target);
        $fair *= 1 + $this->gauss() * $cfg['volatility_pct'] / 100;
        $fair += ($target - $fair) * ($strike ? 0.6 : $cfg['reversion']);
        if (random_int(1, 1000) <= $cfg['jump_per_mille']) {
            $fair *= 1 + (random_int(0, 1) ? 1 : -1) * random_int($cfg['jump_pct'][0], $cfg['jump_pct'][1]) / 100;
        }
        $base = (int) config('game.bots.gold_price');
        $fair = max($base * (100 - $cfg['band_pct']) / 100, min($base * (100 + $cfg['band_pct']) / 100, $fair));
        Cache::put(self::FAIR_KEY, $fair, now()->addDay());

        return max(1, (int) round($fair));
    }

    /** How much dearer gold is while the bots are short of it: (float / held) ^ scarcity, kept between 0.5 and 3. */
    private function scarcity(): float
    {
        $cfg = config('game.bots.market');
        $float = (int) ($cfg['float_gold'] ?? 0);
        if ($float <= 0) {
            return 1.0;
        }

        return max(0.5, min(3.0, ($float / max(1, self::botGold())) ** $cfg['scarcity']));
    }

    /** Where the fair price settles with a full float: halfway between the normal price and the week's median trade. */
    private function anchor(): float
    {
        $base = (float) config('game.bots.gold_price');
        $prices = ExchangeFill::where('created_at', '>', now()->subWeek())->latest('id')->limit(200)->pluck('price')->sort()->values();

        return $prices->isEmpty() ? $base : ($base + $prices[intdiv($prices->count(), 2)]) / 2;
    }

    private function mid(): ?float
    {
        $book = $this->exchange->book(1);
        $bid = $book['bids'][0]['price'] ?? null;
        $ask = $book['asks'][0]['price'] ?? null;

        return $bid && $ask ? ($bid + $ask) / 2 : null;
    }

    /** A market maker: replaces its stale quotes with a fresh buy and sell either side of the fair price. */
    private function quote(Character $bot, int $fair, array $cfg): bool
    {
        foreach (ExchangeOrder::where('character_id', $bot->id)->where('status', 'open')->where('created_at', '<', now()->subMinutes($cfg['quote_minutes']))->get() as $old) {
            $this->exchange->cancel($bot, $old);
        }
        $open = ExchangeOrder::where('character_id', $bot->id)->where('status', 'open')->count();
        if ($open > config('game.exchange.max_open_orders') - 2) {
            return false;
        }
        $bot->refresh();
        $spread = random_int($cfg['spread_pct'][0] * 10, $cfg['spread_pct'][1] * 10) / 1000;
        $bid = max(1, (int) floor($fair * (1 - $spread)));
        $ask = max($bid + 1, (int) ceil($fair * (1 + $spread)));
        $did = false;
        $qty = random_int($cfg['quote_gold'][0], $cfg['quote_gold'][1]);
        if ($bot->silver - $bid * $qty >= $cfg['silver_reserve']) {
            $this->exchange->place($bot, 'buy', $bid, $qty);
            $did = true;
        }
        $qty = min(random_int($cfg['quote_gold'][0], $cfg['quote_gold'][1]), (int) $bot->gold - $cfg['gold_reserve']);
        if ($qty >= 1) {
            $this->exchange->place($bot->refresh(), 'sell', $ask, $qty);
            $did = true;
        }

        return $did;
    }

    /**
     * A trader: buys from the cheapest seller or sells to the best buyer,
     * leaning toward buying when the market is under the fair price. It
     * only trades at a price within a few % of fair.
     */
    private function take(Character $bot, int $fair, array $cfg): bool
    {
        $book = $this->exchange->book(1);
        $ask = $book['asks'][0] ?? null;
        $bid = $book['bids'][0] ?? null;
        $mid = $ask && $bid ? ($ask['price'] + $bid['price']) / 2 : ($ask['price'] ?? $bid['price'] ?? $fair);
        // 50/50 at fair, up to 90/10 when the market is 5% or more off it.
        $lean = max(-0.4, min(0.4, ($fair - $mid) / $mid * 8));
        $buy = random_int(1, 1000) <= (int) round((0.5 + $lean) * 1000);
        $limit = $cfg['take_within_pct'] / 100;
        $want = random_int($cfg['take_gold'][0], $cfg['take_gold'][1]);
        if ($buy && $ask && $ask['price'] <= $fair * (1 + $limit)) {
            $qty = min($want, $ask['gold'], intdiv(max(0, (int) $bot->silver - $cfg['silver_reserve']), $ask['price']));
            if ($qty >= 1) {
                $this->exchange->place($bot, 'buy', $ask['price'], $qty);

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
