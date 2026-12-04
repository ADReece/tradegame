<?php

namespace App\Events;

use App\Models\RaidStrike;
use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/** Someone struck a raid or world boss: a line for everyone's live log. */
class RaidStruck implements ShouldBroadcast
{
    use Dispatchable;

    public function __construct(public RaidStrike $strike) {}

    public function broadcastOn(): array
    {
        return [new Channel('raids')];
    }

    public function broadcastAs(): string
    {
        return 'raid.struck';
    }

    public function broadcastWith(): array
    {
        return ['raidId' => $this->strike->raid_id, 'entry' => $this->strike->loadMissing('character.user', 'enemy')->entry()];
    }
}
