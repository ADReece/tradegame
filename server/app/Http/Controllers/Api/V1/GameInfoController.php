<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Rarity;
use App\Enums\Slot;
use App\Http\Resources\EnemyResource;
use App\Models\Enemy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Static game data clients need to render things. No sign-in required. */
class GameInfoController
{
    /** Changes only with a deploy or a balance publish: let browsers reuse it briefly. */
    private const CACHE = 'private, max-age=300';

    public function info(): JsonResponse
    {
        return response()->json([
            'rarities' => collect(Rarity::cases())->map(fn ($r) => ['id' => $r->value, 'name' => $r->label(), 'key' => $r->key()]),
            'slots' => collect(Slot::cases())->map(fn ($s) => ['id' => $s->value, 'name' => $s->label(), 'wearable' => $s->isWearable()]),
            'energy' => config('game.energy'),
            'effects' => config('game.effects'),
            'pvp' => config('game.pvp'),
            'auction' => config('game.auction'),
            'level_cap' => config('game.level_cap'),
            'chat' => ['max_length' => config('game.chat.max_length')],
        ])->header('Cache-Control', self::CACHE);
    }

    /** Every creature, grouped by zone. ?zone= to filter. */
    public function bestiary(Request $request): JsonResponse
    {
        $enemies = Enemy::where('is_boss', false)->when($request->query('zone'), fn ($q, $z) => $q->where('zone', $z))->orderBy('level')->orderBy('rarity')->get();

        return response()->json(['zones' => $enemies->groupBy('zone')->map(fn ($list, $zone) => ['zone' => $zone, 'min_level' => $list->min('level'), 'max_level' => $list->max('level'), 'enemies' => EnemyResource::collection($list)])->values()])
            ->header('Cache-Control', self::CACHE);
    }
}
