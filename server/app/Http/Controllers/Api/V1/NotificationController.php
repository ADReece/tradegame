<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\ChatMessageResource;
use App\Models\ChatMessage;
use App\Models\Parcel;
use App\Services\Game\ParcelService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Game notifications: private messages from the game to you (fights,
 * parties, trades, admin notices). They used to appear in chat.
 */
class NotificationController extends Controller
{
    public function __construct(private readonly ParcelService $parcels) {}

    /** The latest notices, plus any older ones with silver or items still to collect. */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $mine = fn () => ChatMessage::where('recipient_id', $user->id)->whereNull('sender_id');
        $with = ['item', 'about', 'parcel.item'];
        $latest = $mine()->with($with)->latest('id')->limit(40)->get();
        $waiting = $mine()->with($with)->whereHas('parcel', fn ($q) => $q->waiting())->whereNotIn('id', $latest->modelKeys())->latest('id')->get();

        return response()->json([
            'notifications' => ChatMessageResource::collection($latest->concat($waiting)->sortByDesc('id')->values()),
            // How many notices have silver or items waiting to be collected.
            'to_collect' => $user->character ? Parcel::where('character_id', $user->character->id)->waiting()->count() : 0,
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

    /** Collects the silver and items sent with one notice. */
    public function collect(Request $request, Parcel $parcel): JsonResponse
    {
        $this->parcels->collect($this->character($request), $parcel);

        return $this->result($request, ['collected' => 1]);
    }

    /** Collects everything waiting in your notifications. */
    public function collectAll(Request $request): JsonResponse
    {
        return $this->result($request, ['collected' => $this->parcels->collectAll($this->character($request))]);
    }
}
