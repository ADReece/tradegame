<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\EnemyResource;
use App\Http\Resources\ItemResource;
use App\Http\Resources\PlayerResource;
use App\Models\Enemy;
use App\Models\Item;
use App\Models\User;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Quick search across players, items and creatures by name (the "/" search box). */
#[Group('Leaderboards & Search', description: 'Daily leaderboards and cross-entity search across players, items, and creatures.', weight: 65)]
class SearchController extends Controller
{
    private const LIMIT = 6;

    /**
     * Search players, items, and creatures.
     *
     * Matches up to 6 players, 6 items, and 6 enemies whose names contain `q` (prefix matches ranked first).
     */
    public function __invoke(Request $request): JsonResponse
    {
        $q = trim($request->validate(['q' => ['required', 'string', 'max:60']])['q']);
        if ($q === '') {
            return response()->json(['players' => [], 'items' => [], 'enemies' => []]);
        }
        $me = $this->character($request);
        // What you type is matched literally ("!" escapes LIKE wildcards on every database).
        $like = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q);
        // Names starting with what you typed come first, then shorter names.
        $match = fn (Builder $b) => $b->whereRaw("name LIKE ? ESCAPE '!'", ["%{$like}%"])
            ->orderByRaw("CASE WHEN name LIKE ? ESCAPE '!' THEN 0 ELSE 1 END", ["{$like}%"])->orderByRaw('LENGTH(name)')->orderBy('name')->limit(self::LIMIT);

        $players = $match(User::query()->whereHas('character'))->with('character.user')->get()
            ->map(fn (User $u) => (new PlayerResource($u->character))->resolve() + ['is_me' => $u->character->id === $me->id]);

        return response()->json([
            'players' => $players,
            'items' => ItemResource::collection($match(Item::query())->get()),
            'enemies' => EnemyResource::collection($match(Enemy::query())->get()),
        ]);
    }
}
