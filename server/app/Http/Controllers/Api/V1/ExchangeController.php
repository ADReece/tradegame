<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\ExchangeOrder;
use App\Services\Game\ExchangeService;
use App\Services\Game\MarketService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Gold <-> silver exchange between players. Prices are silver per gold. */
class ExchangeController extends Controller
{
    public function __construct(private readonly ExchangeService $exchange) {}

    /** The order book, recent prices, and your open orders. */
    public function index(Request $request): JsonResponse
    {
        $c = $this->character($request);
        $mine = ExchangeOrder::where('character_id', $c->id)->where('status', 'open')->latest('id')->get();

        return response()->json($this->exchange->book() + $this->exchange->stats() + [
            'fee_pct' => config('game.exchange.fee_pct'),
            'max_open_orders' => config('game.exchange.max_open_orders'),
            'supply' => MarketService::supply(),
            'my_orders' => $mine->map(fn ($o) => $this->order($o)),
            'my_trades' => $this->exchange->tradesOf($c),
        ]);
    }

    /** Price candles for the chart (?interval=5m|15m|1h|4h|1d). */
    public function candles(Request $request): JsonResponse
    {
        $interval = $request->validate(['interval' => ['nullable', 'in:'.implode(',', array_keys(ExchangeService::INTERVALS))]])['interval'] ?? '15m';

        return response()->json(['interval' => $interval, 'seconds' => ExchangeService::INTERVALS[$interval], 'candles' => $this->exchange->candles($interval)]);
    }

    /** Place a buy or sell order for gold at a silver price per gold. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['side' => ['required', 'in:buy,sell'], 'price' => ['required', 'integer', 'min:1'], 'quantity' => ['required', 'integer', 'min:1']]);
        $r = $this->exchange->place($this->character($request), $data['side'], $data['price'], $data['quantity']);
        $filled = array_sum(array_map(fn ($f) => $f->quantity, $r['fills']));

        return $this->result($request, ['order' => $this->order($r['order']), 'filled_now' => $filled, 'fills' => array_map(fn ($f) => ['gold' => $f->quantity, 'price' => $f->price], $r['fills'])], status: 201);
    }

    public function cancel(Request $request, ExchangeOrder $order): JsonResponse
    {
        return $this->result($request, ['order' => $this->order($this->exchange->cancel($this->character($request), $order))]);
    }

    private function order(ExchangeOrder $o): array
    {
        return ['id' => $o->id, 'side' => $o->side, 'price' => $o->price, 'quantity' => $o->quantity, 'remaining' => $o->remaining, 'status' => $o->status, 'created_at' => $o->created_at?->toIso8601String()];
    }
}
