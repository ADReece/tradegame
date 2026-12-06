<?php

namespace App\Events;

use App\Http\Resources\ChatMessageResource;
use App\Models\Character;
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
            return self::members($this->message->guild_id);
        }
        if ($this->message->recipient_id === null) {
            return [new Channel('chat.world')];
        }

        return array_values(array_filter([
            new PrivateChannel('users.'.$this->message->recipient_id),
            $this->message->sender_id ? new PrivateChannel('users.'.$this->message->sender_id) : null,
        ]));
    }

    /**
     * Guild chat goes to each current member's own channel, so leaving or
     * being kicked cuts it off at once.
     *
     * @return list<PrivateChannel>
     */
    public static function members(int $guildId): array
    {
        return Character::where('guild_id', $guildId)->pluck('user_id')->map(fn (int $id) => new PrivateChannel('users.'.$id))->all();
    }

    public function broadcastAs(): string
    {
        return 'chat.message';
    }

    public function broadcastWith(): array
    {
        return (new ChatMessageResource($this->message->loadMissing('sender', 'recipient', 'item', 'about', 'parcel.item')))->resolve();
    }
}
