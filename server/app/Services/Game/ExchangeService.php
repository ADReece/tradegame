<?php

namespace App\Services\Game;

use App\Events\ExchangeUpdated;
use App\Game\GameException;
use App\Models\Character;
use App\Models\ExchangeFill;
use App\Models\ExchangeOrder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Gold <-> silver exchange between players: a limit order book. Gold is only
 * ever moved between players, never created. Orders match on placement by
 * best price, then oldest first, at the resting order's price.
 */
class ExchangeService
{
    /** Candle sizes for the price chart, in seconds. */
    public const INTERVALS = ['5m' => 300, '15m' => 900, '1h' => 3600, '4h' => 14400, '1d' => 86400];

    /** While batching (see quietly()), changes are counted here instead of broadcast one by one. */
    private ?array $batch = null;

    public function __construct(private readonly CharacterService $characters) {}

    /**
     * Runs $fn with the exchange's live updates held back, then sends one
     * update for everything it changed (bots trade in bursts).
     */
    public function quietly(callable $fn): mixed
    {
        $outer = $this->batch === null;
        $this->batch ??= ['changed' => false, 'trades' => 0];
        try {
            return $fn();
        } finally {
            if ($outer) {
                $b = $this->batch;
                $this->batch = null;
                if ($b['changed']) {
                    $this->changed($b['trades']);
                }
            }
        }
    }

    /** Tells pages showing the exchange that it changed. */
    private function changed(int $trades): void
    {
        if ($this->batch !== null) {
            $this->batch['changed'] = true;
            $this->batch['trades'] += $trades;

            return;
        }
        event(new ExchangeUpdated(ExchangeFill::latest('id')->value('price'), $trades));
    }

    public static function fee(int $silver): int
    {
        return (int) ceil($silver * config('game.exchange.fee_pct'));
    }

    /** Minimum allowed silver-per-gold price for buy orders, anchored to MarketService::fairPrice(). */
    public static function minBuyPrice(): int
    {
        $pct = (float) config('game.exchange.min_buy_pct', 0);
        if ($pct <= 0) {
            return 1;
        }

        return max(1, (int) floor(app(MarketService::class)->fairPrice() * $pct));
    }

    /** Silver currently locked in a character's open buy orders. */
    public static function buyEscrow(Character $c): int
    {
        return (int) ExchangeOrder::where('character_id', $c->id)
            ->where('status', 'open')
            ->where('side', 'buy')
            ->selectRaw('COALESCE(SUM(remaining * price), 0) as s')
            ->value('s');
    }

    /**
     * Cancels open buy orders (lowest-priced first) inside an existing
     * transaction until at least $need silver is freed, returning the exact
     * silver released so the caller can credit $c->silver before saving.
     */
    public function liquidateBuyEscrow(Character $c, int $need): int
    {
        if ($need <= 0) {
            return 0;
        }
        $orders = ExchangeOrder::where('character_id', $c->id)
            ->where('status', 'open')
            ->where('side', 'buy')
            ->orderBy('price')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        $freed = 0;
        foreach ($orders as $order) {
            if ($freed >= $need) {
                break;
            }
            $freed += $order->remaining * $order->price;
            $order->update(['status' => 'cancelled']);
        }
        if ($freed > 0) {
            DB::afterCommit(fn () => $this->changed(0));
        }

        return $freed;
    }

    /** Places an order, fills what it can immediately, and returns it with its fills. */
    public function place(Character $c, string $side, int $price, int $quantity): array
    {
        if (! in_array($side, ['buy', 'sell'], true)) {
            throw new GameException('Choose buy or sell.');
        }
        if ($price < 1 || $price > config('game.exchange.max_price') || $quantity < 1 || $quantity > config('game.exchange.max_quantity')) {
            throw new GameException('That price or amount is out of range.');
        }
        if ($side === 'buy') {
            $minBuy = self::minBuyPrice();
            if ($price < $minBuy) {
                throw new GameException('Buy orders must be at least '.number_format($minBuy).' silver per gold.');
            }
        }
        if (ExchangeOrder::where('character_id', $c->id)->where('status', 'open')->count() >= config('game.exchange.max_open_orders')) {
            throw new GameException('You have too many open orders. Cancel one first.');
        }

        $result = DB::transaction(function () use ($c, $side, $price, $quantity) {
            // Lock all potentially involved characters in ascending ID order BEFORE locking
            // exchange orders, matching PvpService::lockedPair() -> liquidateBuyEscrow() so
            // concurrent PvP pillaging and order matching/cancellation can never deadlock.
            $oppositeSide = $side === 'buy' ? 'sell' : 'buy';
            $oppositeOp = $side === 'buy' ? '<=' : '>=';
            $counterpartyIds = ExchangeOrder::where('side', $oppositeSide)->where('status', 'open')
                ->where('character_id', '<>', $c->id)
                ->where('price', $oppositeOp, $price)
                ->pluck('character_id')->unique()->all();
            $lockedCharIds = array_values(array_unique(array_merge([$c->id], $counterpartyIds)));
            sort($lockedCharIds);
            $lockedChars = Character::whereIn('id', $lockedCharIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            // Escrow the placer's side.
            $me = $lockedChars->get($c->id) ?? Character::lockForUpdate()->findOrFail($c->id);
            if ($side === 'sell') {
                if ($me->gold < $quantity) {
                    throw new GameException('You do not have '.number_format($quantity).' gold.');
                }
                $me->gold -= $quantity;
            } else {
                if ($me->silver < $price * $quantity) {
                    throw new GameException('You need '.number_format($price * $quantity).' silver for that order.');
                }
                $me->silver -= $price * $quantity;
            }
            $me->save();
            $order = ExchangeOrder::create(['character_id' => $me->id, 'side' => $side, 'price' => $price, 'quantity' => $quantity, 'remaining' => $quantity, 'status' => 'open']);

            // Match against the best opposite orders (only from already-locked counterparties).
            $opposite = empty($counterpartyIds)
                ? collect()
                : ExchangeOrder::where('side', $oppositeSide)->where('status', 'open')
                    ->whereIn('character_id', $counterpartyIds)
                    ->where('price', $oppositeOp, $price)
                    ->orderBy('price', $side === 'buy' ? 'asc' : 'desc')->orderBy('id')
                    ->lockForUpdate()->get();
            $fills = [];
            foreach ($opposite as $resting) {
                if ($order->remaining === 0) {
                    break;
                }
                $qty = min($order->remaining, $resting->remaining);
                $at = $resting->price;
                [$buy, $sell] = $side === 'buy' ? [$order, $resting] : [$resting, $order];
                $silver = $at * $qty;
                $fee = self::fee($silver);

                // Buyer gets gold, plus a refund if they escrowed at a higher price.
                Character::whereKey($buy->character_id)->increment('gold', $qty);
                if ($buy->price > $at) {
                    Character::whereKey($buy->character_id)->increment('silver', ($buy->price - $at) * $qty);
                }
                // Seller gets silver minus the fee (their gold is already in escrow).
                Character::whereKey($sell->character_id)->increment('silver', $silver - $fee);

                foreach ([$order, $resting] as $o) {
                    $o->remaining -= $qty;
                    $o->status = $o->remaining === 0 ? 'filled' : 'open';
                    $o->save();
                }
                $fills[] = ExchangeFill::create(['buy_order_id' => $buy->id, 'sell_order_id' => $sell->id, 'quantity' => $qty, 'price' => $at, 'fee' => $fee]);
            }

            return ['order' => $order->fresh(), 'fills' => $fills];
        });
        $this->changed(count($result['fills']));

        return $result;
    }

    public function cancel(Character $c, ExchangeOrder $order): ExchangeOrder
    {
        $cancelled = DB::transaction(function () use ($c, $order) {
            // Lock character before order to match PvpService -> liquidateBuyEscrow lock order.
            Character::lockForUpdate()->findOrFail($c->id);
            $o = ExchangeOrder::lockForUpdate()->findOrFail($order->id);
            if ($o->character_id !== $c->id) {
                throw new GameException('That is not your order.');
            }
            if ($o->status !== 'open') {
                throw new GameException('That order is already closed.');
            }
            $o->side === 'sell'
                ? Character::whereKey($c->id)->increment('gold', $o->remaining)
                : Character::whereKey($c->id)->increment('silver', $o->remaining * $o->price);
            $o->update(['status' => 'cancelled']);

            return $o;
        });
        $this->changed(0);

        return $cancelled;
    }

    /** Price levels: the best bids and asks, with the gold available at each. */
    public function book(int $depth = 12): array
    {
        $levels = fn (string $side, string $dir) => ExchangeOrder::where('side', $side)->where('status', 'open')
            ->selectRaw('price, SUM(remaining) AS gold, COUNT(*) AS orders')->groupBy('price')->orderBy('price', $dir)->limit($depth)->get()
            ->map(fn ($r) => ['price' => (int) $r->price, 'gold' => (int) $r->gold, 'orders' => (int) $r->orders])->all();

        return ['bids' => $levels('buy', 'desc'), 'asks' => $levels('sell', 'asc')];
    }

    /** A trade for display. Side is the taker's: the newer of the two orders made it happen. */
    public static function trade(ExchangeFill $f): array
    {
        return ['id' => $f->id, 'price' => (int) $f->price, 'gold' => (int) $f->quantity, 'side' => $f->buy_order_id > $f->sell_order_id ? 'buy' : 'sell', 'at' => $f->created_at?->toIso8601String()];
    }

    /** The ticker: last price, 24-hour change, range and volume, and the latest trades. */
    public function stats(): array
    {
        $last = ExchangeFill::latest('id')->first();
        $since = now()->subDay();
        $day = ExchangeFill::where('created_at', '>', $since);
        // The price 24 hours ago: the last trade before then, else the first one since.
        $open = ExchangeFill::where('created_at', '<=', $since)->latest('id')->value('price') ?? (clone $day)->orderBy('id')->value('price');
        $change = $last && $open ? $last->price - $open : null;
        // All the gold there is: what everyone holds, plus what's on sale.
        $supply = (int) Character::sum('gold') + (int) ExchangeOrder::where('status', 'open')->where('side', 'sell')->sum('remaining');

        return [
            'last_price' => $last?->price,
            'last_side' => $last ? self::trade($last)['side'] : null,
            'open_24h' => $open,
            'change_24h' => $change,
            'change_pct_24h' => $change !== null ? round($change * 100 / $open, 2) : null,
            'volume_24h' => (int) (clone $day)->sum('quantity'),
            'turnover_24h' => (int) (clone $day)->sum(DB::raw('price * quantity')),
            'trades_24h' => (clone $day)->count(),
            'high_24h' => (clone $day)->max('price'),
            'low_24h' => (clone $day)->min('price'),
            'gold_supply' => $supply,
            'market_cap' => $last ? $supply * $last->price : null,
            'recent' => ExchangeFill::latest('id')->limit(30)->get()->map(fn ($f) => self::trade($f))->all(),
        ];
    }

    /**
     * Price candles for the chart: open, high, low, close and volume per
     * $interval, the newest last. Quiet stretches carry the last price on
     * with no volume; nothing is shown before the first trade.
     *
     * @return list<array{t:int,o:int,h:int,l:int,c:int,v:int}>
     */
    public function candles(string $interval, int $count = 96): array
    {
        $secs = self::INTERVALS[$interval] ?? self::INTERVALS['15m'];
        $start = (intdiv(now()->getTimestamp(), $secs) + 1 - $count) * $secs;
        $from = Carbon::createFromTimestamp($start);
        $close = ExchangeFill::where('created_at', '<', $from)->latest('id')->value('price');
        $buckets = [];
        foreach (ExchangeFill::where('created_at', '>=', $from)->orderBy('id')->get(['price', 'quantity', 'created_at']) as $f) {
            $i = intdiv($f->created_at->getTimestamp() - $start, $secs);
            $p = (int) $f->price;
            $b = $buckets[$i] ?? ['o' => $p, 'h' => $p, 'l' => $p, 'c' => $p, 'v' => 0];
            $buckets[$i] = ['o' => $b['o'], 'h' => max($b['h'], $p), 'l' => min($b['l'], $p), 'c' => $p, 'v' => $b['v'] + (int) $f->quantity];
        }
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            if (isset($buckets[$i])) {
                $close = $buckets[$i]['c'];
                $out[] = ['t' => $start + $i * $secs] + $buckets[$i];
            } elseif ($close !== null) {
                $out[] = ['t' => $start + $i * $secs, 'o' => (int) $close, 'h' => (int) $close, 'l' => (int) $close, 'c' => (int) $close, 'v' => 0];
            }
        }

        return $out;
    }

    /** $c's latest trades, with which side they were on. */
    public function tradesOf(Character $c, int $limit = 20): array
    {
        $mine = ExchangeOrder::where('character_id', $c->id)->select('id');
        $fills = ExchangeFill::where(fn ($q) => $q->whereIn('buy_order_id', $mine)->orWhereIn('sell_order_id', (clone $mine)))->latest('id')->limit($limit)->get();
        $buys = ExchangeOrder::where('character_id', $c->id)->whereIn('id', $fills->pluck('buy_order_id'))->pluck('id')->flip();

        return $fills->map(fn ($f) => ['id' => $f->id, 'side' => isset($buys[$f->buy_order_id]) ? 'buy' : 'sell', 'price' => (int) $f->price, 'gold' => (int) $f->quantity, 'fee' => isset($buys[$f->buy_order_id]) ? 0 : (int) $f->fee, 'at' => $f->created_at?->toIso8601String()])->all();
    }
}
