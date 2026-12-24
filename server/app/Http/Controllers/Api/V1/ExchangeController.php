<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\ExchangeOrder;
use App\Services\Game\ExchangeService;
use App\Services\Game\MarketService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Gold <-> silver exchange between players. Prices are silver per gold. */
#[Group('Gold Exchange', description: 'Limit order book for trading gold and silver between players, OHLCV price candles, and order management.', weight: 90)]
class ExchangeController extends Controller
{
    public function __construct(private readonly ExchangeService $exchange) {}

    /**
     * Get the gold exchange order book and stats.
     *
     * Returns current bids/asks, recent market stats, trading fee percentage, currency supply metrics, your open orders, and your recent fills.
     */
    public function index(Request $request): JsonResponse
    {
        $c = $this->character($request);
        $mine = ExchangeOrder::where('character_id', $c->id)->where('status', 'open')->latest('id')->get();

        return response()->json($this->exchange->book() + $this->exchange->stats() + [
            'fee_pct' => config('game.exchange.fee_pct'),
            'max_open_orders' => config('game.exchange.max_open_orders'),
            'min_buy_price' => ExchangeService::minBuyPrice(),
            'supply' => MarketService::supply(),
            'my_orders' => $mine->map(fn ($o) => $this->order($o)),
            'my_trades' => $this->exchange->tradesOf($c),
        ]);
    }

    /**
     * Get OHLCV price candles.
     *
     * Returns historical silver-per-gold candlestick data for the requested `interval` (`5m`, `15m`, `1h`, `4h`, or `1d`; defaults to `15m`).
     */
    public function candles(Request $request): JsonResponse
    {
        $interval = $request->validate(['interval' => ['nullable', 'in:'.implode(',', array_keys(ExchangeService::INTERVALS))]])['interval'] ?? '15m';

        return response()->json(['interval' => $interval, 'seconds' => ExchangeService::INTERVALS[$interval], 'candles' => $this->exchange->candles($interval)]);
    }

    /**
     * Place a buy or sell limit order for gold.
     *
     * Submits a `buy` or `sell` order for `quantity` gold at `price` silver per gold. Immediately matches crossing orders and rests any remainder on the book.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['side' => ['required', 'in:buy,sell'], 'price' => ['required', 'integer', 'min:1'], 'quantity' => ['required', 'integer', 'min:1']]);
        $r = $this->exchange->place($this->character($request), $data['side'], $data['price'], $data['quantity']);
        $filled = array_sum(array_map(fn ($f) => $f->quantity, $r['fills']));

        return $this->result($request, ['order' => $this->order($r['order']), 'filled_now' => $filled, 'fills' => array_map(fn ($f) => ['gold' => $f->quantity, 'price' => $f->price], $r['fills'])], status: 201);
    }

    /**
     * Cancel an open exchange order.
     *
     * Cancels your open limit order and refunds any unfilled escrowed silver or gold.
     */
    public function cancel(Request $request, ExchangeOrder $order): JsonResponse
    {
        return $this->result($request, ['order' => $this->order($this->exchange->cancel($this->character($request), $order))]);
    }

    private function order(ExchangeOrder $o): array
    {
        return ['id' => $o->id, 'side' => $o->side, 'price' => $o->price, 'quantity' => $o->quantity, 'remaining' => $o->remaining, 'status' => $o->status, 'created_at' => $o->created_at?->toIso8601String()];
    }
}
