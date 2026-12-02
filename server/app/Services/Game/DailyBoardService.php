<?php

namespace App\Services\Game;

use App\Enums\Rarity;
use App\Models\Character;
use App\Models\CrateOpening;
use Illuminate\Support\Facades\DB;

/**
 * Today's leaders (UTC day): experience gained, rating gained and the best
 * crate pulls. Gains are recorded as they happen.
 */
class DailyBoardService
{
    public function addXp(Character $c, int $xp): void
    {
        $this->add($c, 'xp', $xp);
    }

    public function addRating(Character $c, int $delta): void
    {
        $this->add($c, 'rating', $delta);
    }

    private function add(Character $c, string $col, int $amount): void
    {
        if ($amount === 0 || ! $c->id) {
            return;
        }
        $day = now()->utc()->toDateString();
        DB::table('daily_stats')->insertOrIgnore(['character_id' => $c->id, 'day' => $day, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('daily_stats')->where('character_id', $c->id)->where('day', $day)->update([$col => DB::raw("$col + ".(int) $amount), 'updated_at' => now()]);
    }

    /** The top $limit for today in each list, marking the viewer's own rows. */
    public function today(?Character $viewer = null, int $limit = 10): array
    {
        $day = now()->utc()->toDateString();
        $top = function (string $col) use ($day, $limit, $viewer) {
            return DB::table('daily_stats')->join('characters', 'characters.id', '=', 'daily_stats.character_id')->join('users', 'users.id', '=', 'characters.user_id')
                ->where('day', $day)->where("daily_stats.$col", '>', 0)->where('users.name', '<>', 'Bank')
                ->orderByDesc("daily_stats.$col")->orderBy('daily_stats.updated_at')->limit($limit)
                ->get(['users.name', 'characters.level', 'characters.id as character_id', "daily_stats.$col as value"])
                ->map(fn ($r) => ['name' => $r->name, 'level' => (int) $r->level, 'value' => (int) $r->value, 'is_me' => $r->character_id === $viewer?->id])->values();
        };
        $pulls = CrateOpening::with('character.user', 'item', 'crate')->where('created_at', '>=', now()->utc()->startOfDay())
            ->orderByDesc('rarity')->orderBy('created_at')->limit($limit)->get()
            ->map(fn (CrateOpening $o) => [
                'name' => $o->character?->name(), 'is_me' => $o->character_id === $viewer?->id,
                'item' => $o->item?->name, 'item_id' => $o->item_id, 'rarity' => (int) $o->rarity, 'rarity_name' => Rarity::from((int) $o->rarity)->label(),
                'crate' => $o->crate?->name, 'at' => $o->created_at?->toIso8601String(),
            ])->values();

        return ['day' => $day, 'resets_at' => now()->utc()->addDay()->startOfDay()->toIso8601String(), 'xp' => $top('xp'), 'rating' => $top('rating'), 'pulls' => $pulls];
    }
}
