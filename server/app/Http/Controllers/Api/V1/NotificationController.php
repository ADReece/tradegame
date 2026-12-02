<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\ChatMessageResource;
use App\Models\ChatMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Game notifications: private messages from the game to you (fights,
 * parties, trades, admin notices). They used to appear in chat.
 */
class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $mine = fn () => ChatMessage::where('recipient_id', $user->id)->whereNull('sender_id');

        return response()->json([
            'notifications' => ChatMessageResource::collection($mine()->with('item', 'about')->latest('id')->limit(40)->get()),
            'unread' => $mine()->where('id', '>', (int) $user->notices_seen_id)->count(),
            'seen_id' => (int) $user->notices_seen_id,
        ]);
    }

    /** Marks everything up to now as read. */
    public function read(Request $request): JsonResponse
    {
        $user = $request->user();
        $latest = (int) ChatMessage::where('recipient_id', $user->id)->whereNull('sender_id')->max('id');
        if ($latest > (int) $user->notices_seen_id) {
            $user->forceFill(['notices_seen_id' => $latest])->save();
        }

        return response()->json(['unread' => 0, 'seen_id' => max($latest, (int) $user->notices_seen_id)]);
    }
}
