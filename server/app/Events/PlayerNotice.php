<?php

namespace App\Events;

use App\Models\User;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A small live update for one player: someone joined their fight, their party
 * changed, they gained shared experience. With $discord set it also goes to
 * the bot's channel so a linked player gets a DM.
 */
class PlayerNotice implements ShouldBroadcast
{
    use Dispatchable;

    public function __construct(public User $user, public string $type, public array $data = [], public bool $discord = false) {}

    public function broadcastOn(): array
    {
        return array_values(array_filter([
            new PrivateChannel('users.'.$this->user->id),
            $this->discord && $this->user->discord_id ? new PrivateChannel('discord.alerts') : null,
        ]));
    }

    public function broadcastAs(): string
    {
        return 'notice';
    }

    public function broadcastWith(): array
    {
        return ['type' => $this->type, 'data' => $this->data, 'discord_id' => $this->discord ? $this->user->discord_id : null];
    }
}
