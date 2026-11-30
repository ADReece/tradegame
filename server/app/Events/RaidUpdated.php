<?php

namespace App\Events;

use App\Models\Raid;
use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

class RaidUpdated implements ShouldBroadcast
{
    use Dispatchable;

    public function __construct(
        public int $raidId,
        public string $kind,
        public int $hp,
        public int $maxHp,
        public string $status,
        public int $participants,
    ) {}

    public static function from(Raid $raid): self
    {
        return new self($raid->id, $raid->kind, (int) $raid->hp, (int) $raid->max_hp, $raid->status, $raid->participants()->count());
    }

    public function broadcastOn(): array
    {
        return [new Channel('raids')];
    }

    public function broadcastAs(): string
    {
        return 'raid.updated';
    }
}
