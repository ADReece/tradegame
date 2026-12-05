<?php

namespace App\Events;

use App\Http\Resources\RaidResource;
use App\Models\Raid;
use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Http\Request;

/**
 * A boss arriving, falling or escaping, on the public 'raids' channel. The
 * Discord bot posts these: "spawned" with strike buttons, "slain" with who
 * got what, "escaped" to close the post.
 */
class RaidAnnounced implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable;

    /**
     * @param  array<string, mixed>  $raid  RaidResource, as a guest sees it
     * @param  list<array{rank: int, name: string, damage: int, silver: int, xp: int, items: list<array{name: string, quantity: int}>}>  $loot
     */
    public function __construct(public string $type, public array $raid, public array $loot = []) {}

    public static function of(string $type, Raid $raid, array $loot = []): self
    {
        $data = (new RaidResource($raid->fresh(['enemy'])))->resolve(new Request);
        unset($data['my_damage'], $data['my_hits'], $data['my_silver'], $data['my_xp'], $data['my_rank'], $data['my_loot'], $data['feed']);
        $data['leaderboard'] = collect($data['leaderboard'])->map(fn ($b) => ['name' => $b['name'], 'damage' => $b['damage'], 'hits' => $b['hits']])->all();

        // Reverb caps messages at about 10 KB: the top 20 raiders are plenty for a post.
        return new self($type, $data, array_slice($loot, 0, 20));
    }

    public function broadcastOn(): array
    {
        return [new Channel('raids')];
    }

    public function broadcastAs(): string
    {
        return 'raid.'.$this->type;
    }
}
