<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\ChatMessage;
use App\Models\User;
use App\Services\Game\ChatService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Chat moderation: remove messages, mute and unmute players. Guarded by the 'admin' middleware. */
#[Group('Admin — Chat Moderation', description: 'Admin chat moderation: list muted players, delete messages, mute, and unmute players.', weight: 135)]
class AdminChatController extends Controller
{
    public function __construct(private readonly ChatService $chat) {}

    /**
     * List currently muted players and mute presets.
     *
     * Returns all actively muted accounts with their mute expiry and reason, plus the allowed mute durations in minutes.
     */
    public function index(): JsonResponse
    {
        return response()->json([
            'muted' => $this->chat->muted()->map(fn (User $u) => ['name' => $u->name, 'until' => $u->muted_until->toIso8601String(), 'reason' => $u->mute_reason])->values(),
            'mute_minutes' => config('game.chat.mute_minutes'),
        ]);
    }

    /**
     * Remove a chat message.
     *
     * Soft-deletes the specified chat message so clients remove it from chat history.
     */
    public function remove(Request $request, ChatMessage $message): JsonResponse
    {
        $this->chat->remove($request->user(), $message);

        return response()->json(['message' => 'Message removed.', 'id' => $message->id]);
    }

    /**
     * Mute a player in chat.
     *
     * Mutes `player` for `minutes` (from configured mute presets) with an optional `reason` and `purge` flag to also remove their recent messages.
     */
    public function mute(Request $request): JsonResponse
    {
        $data = $request->validate([
            'player' => ['required', 'string', 'max:40'],
            'minutes' => ['required', 'integer', Rule::in(config('game.chat.mute_minutes'))],
            'reason' => ['nullable', 'string', 'max:200'],
            'purge' => ['boolean'],
        ]);
        $target = $this->find($data['player']);
        $this->chat->mute($request->user(), $target, (int) $data['minutes'], $data['reason'] ?? null, (bool) ($data['purge'] ?? false));

        return response()->json(['message' => "{$target->name} is muted until ".$target->muted_until->format('j M H:i').' UTC.', 'until' => $target->muted_until->toIso8601String()]);
    }

    /**
     * Unmute a player in chat.
     *
     * Immediately lifts an active chat mute for the named player.
     */
    public function unmute(Request $request): JsonResponse
    {
        $target = $this->find($request->validate(['player' => ['required', 'string', 'max:40']])['player']);
        $this->chat->unmute($request->user(), $target);

        return response()->json(['message' => "{$target->name} can chat again."]);
    }

    private function find(string $name): User
    {
        return User::where('name', $name)->first() ?? abort(response()->json(['message' => "There is nobody called “{$name}”."], 422));
    }
}
