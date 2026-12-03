<?php

use App\Models\Character;
use App\Services\Game\MarketService;
use Illuminate\Database\Migrations\Migration;

/**
 * The bots' gold float (game.bots.market.float_gold) starts full, so the
 * exchange opens at a normal price instead of jumping to its ceiling while
 * it slowly refills. The new gold is shared evenly among the trading bots.
 */
return new class extends Migration
{
    public function up(): void
    {
        $short = (int) config('game.bots.market.float_gold') - MarketService::botGold();
        $ids = Character::whereHas('user', fn ($q) => $q->where('is_bot', true)->where('name', '<>', 'discord-bot'))->pluck('id');
        if ($short <= 0 || $ids->isEmpty()) {
            return;
        }
        $each = intdiv($short, $ids->count());
        foreach ($ids->values() as $i => $id) {
            if ($n = $each + ($i < $short % $ids->count() ? 1 : 0)) {
                Character::whereKey($id)->increment('gold', $n);
            }
        }
    }

    public function down(): void {}
};
