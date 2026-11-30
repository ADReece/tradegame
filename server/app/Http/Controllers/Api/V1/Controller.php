<?php

namespace App\Http\Controllers\Api\V1;

use App\Game\BattleLog;
use App\Http\Resources\CharacterResource;
use App\Models\Character;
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

        return response()->json(array_merge($data, [
            'log' => $log?->events() ?? [],
            'character' => new CharacterResource($c),
        ]), $status);
    }
}
