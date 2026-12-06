<?php

namespace App\Events;

use App\Http\Resources\ChatMessageResource;
use App\Models\ChatMessage;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ChatMessagePosted implements ShouldBroadcast
{
    use Dispatchable, SerializesModels;

    public function __construct(public ChatMessage $message) {}

    public function broadcastOn(): array
    {
        if ($this->message->guild_id !== null) {
            return [new PrivateChannel('guilds.'.$this->message->guild_id)];
        }
        if ($this->message->recipient_id === null) {
            return [new Channel('chat.world')];
        }

        return array_values(array_filter([
            new PrivateChannel('users.'.$this->message->recipient_id),
            $this->message->sender_id ? new PrivateChannel('users.'.$this->message->sender_id) : null,
        ]));
    }

    public function broadcastAs(): string
    {
        return 'chat.message';
    }

    public function broadcastWith(): array
    {
        return (new ChatMessageResource($this->message->loadMissing('sender', 'recipient', 'item', 'about')))->resolve();
    }
}
