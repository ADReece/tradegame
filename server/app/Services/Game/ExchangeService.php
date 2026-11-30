<?php

namespace App\Services\Game;

use App\Game\GameException;
use App\Models\Character;
use App\Models\ExchangeFill;
use App\Models\ExchangeOrder;
use Illuminate\Support\Facades\DB;

/**
 * Gold <-> silver exchange between players: a limit order book. Gold is only
 * ever moved between players, never created. Orders match on placement by
 * best price, then oldest first, at the resting order's price.
 */
class ExchangeService
{
    public function __construct(private readonly CharacterService $characters) {}

    public static function fee(int $silver): int
    {
        return (int) ceil($silver * config('game.exchange.fee_pct'));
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
        if (ExchangeOrder::where('character_id', $c->id)->where('status', 'open')->count() >= config('game.exchange.max_open_orders')) {
            throw new GameException('You have too many open orders. Cancel one first.');
        }

        return DB::transaction(function () use ($c, $side, $price, $quantity) {
            // Escrow the placer's side.
            $me = Character::lockForUpdate()->findOrFail($c->id);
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

            // Match against the best opposite orders.
            $opposite = ExchangeOrder::where('side', $side === 'buy' ? 'sell' : 'buy')->where('status', 'open')
                ->where('character_id', '<>', $me->id)
                ->where('price', $side === 'buy' ? '<=' : '>=', $price)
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
    }

    public function cancel(Character $c, ExchangeOrder $order): ExchangeOrder
    {
        return DB::transaction(function () use ($c, $order) {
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
    }

    /** Price levels: best 10 bids and asks, with the gold available at each. */
    public function book(): array
    {
        $levels = fn (string $side, string $dir) => ExchangeOrder::where('side', $side)->where('status', 'open')
            ->selectRaw('price, SUM(remaining) AS gold, COUNT(*) AS orders')->groupBy('price')->orderBy('price', $dir)->limit(10)->get()
            ->map(fn ($r) => ['price' => (int) $r->price, 'gold' => (int) $r->gold, 'orders' => (int) $r->orders])->all();

        return ['bids' => $levels('buy', 'desc'), 'asks' => $levels('sell', 'asc')];
    }

    public function stats(): array
    {
        $last = ExchangeFill::latest('id')->first();
        $day = ExchangeFill::where('created_at', '>', now()->subDay());

        return [
            'last_price' => $last?->price,
            'volume_24h' => (int) (clone $day)->sum('quantity'),
            'high_24h' => (clone $day)->max('price'),
            'low_24h' => (clone $day)->min('price'),
            'recent' => ExchangeFill::latest('id')->limit(15)->get()->map(fn ($f) => ['price' => $f->price, 'gold' => $f->quantity, 'at' => $f->created_at?->toIso8601String()])->all(),
        ];
    }
}
