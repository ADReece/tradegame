<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\ChatMessage;
use App\Models\User;
use App\Services\Game\ChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Chat moderation: remove messages, mute and unmute players. Guarded by the 'admin' middleware. */
class AdminChatController extends Controller
{
    public function __construct(private readonly ChatService $chat) {}

    /** Players muted right now, and the mute lengths on offer. */
    public function index(): JsonResponse
    {
        return response()->json([
            'muted' => $this->chat->muted()->map(fn (User $u) => ['name' => $u->name, 'until' => $u->muted_until->toIso8601String(), 'reason' => $u->mute_reason])->values(),
            'mute_minutes' => config('game.chat.mute_minutes'),
        ]);
    }

    public function remove(Request $request, ChatMessage $message): JsonResponse
    {
        $this->chat->remove($request->user(), $message);

        return response()->json(['message' => 'Message removed.', 'id' => $message->id]);
    }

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
