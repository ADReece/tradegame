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
        public int $stage = 1,
        public int $stageCount = 1,
        public ?array $boss = null,
    ) {}

    /** Health and status; for a raid of several bosses, also which one is up (1-based) and who it is. */
    public static function from(Raid $raid): self
    {
        $boss = $raid->enemy;

        return new self($raid->id, $raid->kind, (int) $raid->hp, (int) $raid->max_hp, $raid->status, $raid->participants()->count(),
            (int) $raid->stage + 1, $raid->stageCount(), $boss ? ['name' => $boss->name, 'level' => (int) $boss->level] : null);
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
