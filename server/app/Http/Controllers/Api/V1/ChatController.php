<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\ChatMessageResource;
use App\Services\Game\ChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ChatController extends Controller
{
    public function __construct(private readonly ChatService $chat) {}

    /** World chat, guild chat and your whispers newer than ?after=<id>. ?only=whispers|guild for just those. */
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

    /** Send a message. "/w name text" or the `to` field whispers; "/r text" replies; "/g text" or channel=guild talks to your guild. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['text' => ['required', 'string', 'max:400'], 'to' => ['nullable', 'string', 'max:20'], 'channel' => ['nullable', 'in:world,guild']]);
        $msg = $this->chat->send($request->user(), $data['text'], $data['to'] ?? null, $data['channel'] ?? null);

        return response()->json(['message' => new ChatMessageResource($msg)], 201);
    }
}
