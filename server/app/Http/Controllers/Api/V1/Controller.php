<?php

namespace App\Http\Controllers\Api\V1;

use App\Game\BattleLog;
use App\Http\Resources\CharacterResource;
use App\Http\Resources\ItemResource;
use App\Models\Character;
use App\Models\Item;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

abstract class Controller
{
    protected function character(Request $request): Character
    {
        return $request->user()->character;
    }

    /** Standard action response: what happened, the log, and the character afterwards. */
    protected function result(Request $request, array $data = [], ?BattleLog $log = null, int $status = 200): JsonResponse
    {
        $c = $this->character($request)->fresh(['user', 'equipped.item']);

        $events = $log?->events() ?? [];
        $ids = array_values(array_unique(array_filter(array_map(fn ($e) => $e['data']['item_id'] ?? null, $events))));

        return response()->json(array_merge($data, [
            'log' => $events,
            // The items the log mentions (loot, crates...), so clients can show them.
            'log_items' => $ids ? ItemResource::collection(Item::whereIn('id', $ids)->get())->resolve() : [],
            'character' => new CharacterResource($c),
        ]), $status);
    }
}
