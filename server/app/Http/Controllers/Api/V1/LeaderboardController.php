<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\Game\DailyBoardService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Leaderboards & Search', description: 'Daily leaderboards and cross-entity search across players, items, and creatures.', weight: 65)]
class LeaderboardController extends Controller
{
    public function __construct(private readonly DailyBoardService $board) {}

    /**
     * Get today's daily leaderboard.
     *
     * Returns today's top players by experience gained, rating gained, and notable crate pulls.
     */
    public function daily(Request $request): JsonResponse
    {
        return response()->json($this->board->today($request->user()?->character));
    }
}
