<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\Game\DailyBoardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LeaderboardController extends Controller
{
    public function __construct(private readonly DailyBoardService $board) {}

    /** Today's leaders: experience gained, rating gained and the best crate pulls. */
    public function daily(Request $request): JsonResponse
    {
        return response()->json($this->board->today($request->user()?->character));
    }
}
