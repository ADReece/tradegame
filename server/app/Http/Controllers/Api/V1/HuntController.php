<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\EnemyResource;
use App\Services\Game\HuntService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HuntController extends Controller
{
    public function __construct(private readonly HuntService $hunts) {}

    /** Search the wilds and fight whatever you find. */
    public function store(Request $request): JsonResponse
    {
        $r = $this->hunts->hunt($this->character($request));

        return $this->result($request, [
            'outcome' => $r['outcome'],
            'enemy' => new EnemyResource($r['enemy']),
            'rounds' => $r['rounds'],
            'rewards' => $r['rewards'],
        ], $r['log']);
    }
}
