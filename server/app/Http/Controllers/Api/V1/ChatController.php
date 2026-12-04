<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\ChatMessageResource;
use App\Services\Game\ChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ChatController extends Controller
{
    public function __construct(private readonly ChatService $chat) {}

    /** World chat and your whispers newer than ?after=<id>. ?only=whispers for whispers only. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['after' => ['nullable', 'integer', 'min:0'], 'only' => ['nullable', 'in:whispers']]);

        return response()->json([
            'messages' => ChatMessageResource::collection($this->chat->visibleTo($request->user(), (int) ($data['after'] ?? 0), $data['only'] ?? null)),
            // Messages moderators removed recently, so clients can drop ones they already show.
            'removed' => $this->chat->removedRecently($request->user()),
            'muted_until' => $request->user()->isMuted() ? $request->user()->muted_until->toIso8601String() : null,
        ]);
    }

    /** Send a message. "/w name text" or the `to` field whispers; "/r text" replies. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['text' => ['required', 'string', 'max:400'], 'to' => ['nullable', 'string', 'max:20']]);
        $msg = $this->chat->send($request->user(), $data['text'], $data['to'] ?? null);

        return response()->json(['message' => new ChatMessageResource($msg)], 201);
    }
}
