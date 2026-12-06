<?php

namespace App\Events;

use App\Models\ChatMessage;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/** Moderators removed these messages; clients drop them. All world, all one guild's, or all whispers. */
class ChatMessageRemoved implements ShouldBroadcast
{
    use Dispatchable;

    /** @var list<int> */
    public array $ids;

    /** @var list<int> */
    private array $users;

    private bool $world;

    private ?int $guild;

    /** @param  list<ChatMessage>  $messages */
    public function __construct(array $messages)
    {
        $this->ids = array_map(fn (ChatMessage $m) => $m->id, $messages);
        $this->guild = $messages[0]->guild_id;
        $this->world = $messages[0]->recipient_id === null && $this->guild === null;
        $this->users = array_values(array_unique(array_filter(array_merge(...array_map(fn (ChatMessage $m) => [$m->recipient_id, $m->sender_id], $messages)))));
    }

    public function broadcastOn(): array
    {
        if ($this->guild !== null) {
            return [new PrivateChannel('guilds.'.$this->guild)];
        }
        if ($this->world) {
            return [new Channel('chat.world')];
        }

        return array_map(fn (int $id) => new PrivateChannel('users.'.$id), $this->users);
    }

    public function broadcastAs(): string
    {
        return 'chat.removed';
    }

    public function broadcastWith(): array
    {
        return ['ids' => $this->ids];
    }
}
