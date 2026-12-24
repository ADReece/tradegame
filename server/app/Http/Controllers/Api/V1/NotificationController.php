<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\ChatMessageResource;
use App\Models\ChatMessage;
use App\Models\Parcel;
use App\Services\Game\ParcelService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Game notifications: private messages from the game to you (fights,
 * parties, trades, admin notices). They used to appear in chat.
 */
#[Group('Notifications & Parcels', description: 'Private system notices and collectible item/silver parcels from auctions, raids, and trades.', weight: 105)]
class NotificationController extends Controller
{
    public function __construct(private readonly ParcelService $parcels) {}

    /**
     * List notifications and uncollected parcels.
     *
     * Returns your 40 latest system notifications plus any older notifications with uncollected silver or item parcels, along with unread and collectible counts.
     */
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

    /**
     * Mark all notifications as read.
     *
     * Advances your `notices_seen_id` pointer to the latest notification ID.
     */
    public function read(Request $request): JsonResponse
    {
        $user = $request->user();
        $latest = (int) ChatMessage::where('recipient_id', $user->id)->whereNull('sender_id')->max('id');
        if ($latest > (int) $user->notices_seen_id) {
            $user->forceFill(['notices_seen_id' => $latest])->save();
        }

        return response()->json(['unread' => 0, 'seen_id' => max($latest, (int) $user->notices_seen_id)]);
    }

    /**
     * Collect a single notification parcel.
     *
     * Claims the silver and/or items attached to the specified parcel into your character's wallet and bags.
     */
    public function collect(Request $request, Parcel $parcel): JsonResponse
    {
        $this->parcels->collect($this->character($request), $parcel);

        return $this->result($request, ['collected' => 1]);
    }

    /**
     * Collect all waiting parcels.
     *
     * Claims silver and items from every uncollected parcel waiting in your notifications.
     */
    public function collectAll(Request $request): JsonResponse
    {
        return $this->result($request, ['collected' => $this->parcels->collectAll($this->character($request))]);
    }
}
