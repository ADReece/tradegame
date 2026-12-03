<?php

namespace App\Events;

use App\Models\PendingAttack;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** An attack has been fought: the attacker's screen can stop waiting, the defender's drop its Counter button. */
class AttackSettled implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(public PendingAttack $pending) {}

    public function broadcastOn(): array
    {
        $this->pending->loadMissing('attacker.user', 'defender.user');

        return [
            new PrivateChannel('users.'.$this->pending->attacker->user->id),
            new PrivateChannel('users.'.$this->pending->defender->user->id),
        ];
    }

    public function broadcastAs(): string
    {
        return 'pvp.settled';
    }

    public function broadcastWith(): array
    {
        return ['id' => $this->pending->id, 'countered' => $this->pending->countered_at !== null];
    }
}
