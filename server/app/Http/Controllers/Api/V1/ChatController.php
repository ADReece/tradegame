<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\ChatMessageResource;
use App\Services\Game\ChatService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Chat', description: 'World chat, guild chat, and private whispers.', weight: 110)]
class ChatController extends Controller
{
    public function __construct(private readonly ChatService $chat) {}

    /**
     * Fetch recent chat messages.
     *
     * Returns world chat, guild chat, and private whispers newer than `after` (message ID). Filter with `only=whispers` or `only=guild`. Also returns recently moderated message IDs and active mute expiry.
     */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['after' => ['nullable', 'integer', 'min:0'], 'only' => ['nullable', 'in:whispers,guild']]);
        $guild = $request->user()->character?->guild;

        return response()->json([
            'messages' => ChatMessageResource::collection($this->chat->visibleTo($request->user(), (int) ($data['after'] ?? 0), $data['only'] ?? null)),
            // Messages moderators removed recently, so clients can drop ones they already show.
            'removed' => $this->chat->removedRecently($request->user()),
            // Your guild, for its chat tab and live channel.
            'guild' => $guild ? ['id' => $guild->id, 'name' => $guild->name, 'tag' => $guild->tag] : null,
            'muted_until' => $request->user()->isMuted() ? $request->user()->muted_until->toIso8601String() : null,
        ]);
    }

    /**
     * Send a chat message.
     *
     * Sends a message to world chat, guild chat (`channel=guild` or `/g text`), or a private whisper (`to=<name>`, `/w name text`, or `/r text` to reply). Rate-limited to 30 messages/minute.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['text' => ['required', 'string', 'max:400'], 'to' => ['nullable', 'string', 'max:20'], 'channel' => ['nullable', 'in:world,guild']]);
        $msg = $this->chat->send($request->user(), $data['text'], $data['to'] ?? null, $data['channel'] ?? null);

        return response()->json(['message' => new ChatMessageResource($msg)], 201);
    }
}
