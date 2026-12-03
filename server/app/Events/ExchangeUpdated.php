<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/** The gold exchange changed (an order placed, filled or cancelled): pages showing it refresh. */
class ExchangeUpdated implements ShouldBroadcast
{
    use Dispatchable;

    public function __construct(
        public ?int $lastPrice,
        /** Trades made by this change. */
        public int $trades,
    ) {}

    public function broadcastOn(): array
    {
        return [new Channel('exchange')];
    }

    public function broadcastAs(): string
    {
        return 'exchange.updated';
    }
}
