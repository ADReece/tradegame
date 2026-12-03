<?php

namespace App\Events;

use App\Models\PendingAttack;
use App\Services\Game\PvpService;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Someone is attacking you and you have a few seconds to counter. Goes to
 * your own channel (the web client) and, if you linked Discord, to the bot
 * so it can DM you a Counter button.
 */
class AttackIncoming implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(public PendingAttack $pending) {}

    public function broadcastOn(): array
    {
        $user = $this->pending->defender->user;

        return array_values(array_filter([
            new PrivateChannel('users.'.$user->id),
            $user->discord_id ? new PrivateChannel('discord.alerts') : null,
        ]));
    }

    public function broadcastAs(): string
    {
        return 'pvp.incoming';
    }

    public function broadcastWith(): array
    {
        return app(PvpService::class)->pendingPayload($this->pending) + ['discord_id' => $this->pending->defender->user->discord_id];
    }
}
