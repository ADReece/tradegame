<?php

namespace App\Services\Game;

use App\Game\Balance;
use App\Game\BattleLog;
use App\Game\GameException;
use App\Models\Character;
use App\Models\Item;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CharacterService
{
    public function __construct(private readonly InventoryService $inventory) {}

    /**
     * Runs $fn inside a transaction with the character row locked, then
     * returns its result. Every state change to a character goes through here.
     *
     * @template T
     * @param  callable(Character):T  $fn
     * @return T
     */
    public function locked(Character|int $character, callable $fn): mixed
    {
        $id = $character instanceof Character ? $character->id : $character;

        return DB::transaction(function () use ($id, $fn) {
            $c = Character::lockForUpdate()->findOrFail($id);

            return $fn($c);
        });
    }

    /** Locks two characters in id order (no deadlocks) and passes them in argument order. */
    public function lockedPair(int $a, int $b, callable $fn): mixed
    {
        return DB::transaction(function () use ($a, $b, $fn) {
            $rows = Character::whereIn('id', [$a, $b])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if (! $rows->has($a) || ! $rows->has($b)) {
                throw new GameException('That player no longer exists.');
            }

            return $fn($rows[$a], $rows[$b]);
        }, attempts: 5);
    }

    public function createFor(User $user): Character
    {
        return DB::transaction(function () use ($user) {
            $c = $user->character()->create([
                'regen_at' => now(),
                'last_seen_at' => now(),
                'gold' => config('game.starter_gold'),
                // New players get time to find their feet before anyone can attack them.
                'shield_until' => $user->is_bot ? null : now()->addHours(config('game.pvp.new_player_shield_hours')),
            ])->refresh(); // load the column defaults (level 1, 100 HP...)
            foreach (config('game.starter_kit') as $key => $qty) {
                if ($id = Item::idByKey($key)) {
                    $this->inventory->give($c, $id, $qty, bound: in_array($key, config('game.starter_bound'), true));
                }
            }
            // Wear the starter gear straight away.
            foreach (['bronze_sword', 'bronze_shield', 'bronze_armour'] as $key) {
                if ($item = Item::byKey($key)) {
                    $this->inventory->equip($c, $item);
                }
            }
            $c->hp = $c->effectiveMaxHp();
            $c->save();

            return $c->fresh();
        });
    }

    /**
     * Applies regeneration earned since the last tick: 10% of max HP and 3
     * energy per minute, plus gear bonuses. Called lazily before actions and
     * from the scheduler for everyone, so the game works with or without it.
     */
    public function regen(Character $c): Character
    {
        $now = now();
        if ($c->regen_at === null) {
            $c->regen_at = $now;
            $c->save();

            return $c;
        }
        $ticks = min(config('game.regen.max_minutes'), intdiv($now->getTimestamp() - $c->regen_at->getTimestamp(), 60));
        if ($ticks < 1) {
            return $c;
        }
        $fx = $c->effects();
        $maxHp = $c->effectiveMaxHp();
        $heal = (int) ceil($maxHp * (config('game.regen.hp_pct_per_minute') + ($fx['hp_regen_pct'] ?? 0)) / 100) * $ticks;
        $energy = (config('game.regen.energy_per_minute') + ($fx['energy_regen'] ?? 0)) * $ticks;
        $c->hp = min($maxHp, $c->hp + $heal);
        $c->energy = min($c->max_energy, $c->energy + $energy);
        $c->regen_at = $c->regen_at->addMinutes($ticks);
        $c->save();

        return $c;
    }

    /** Whether at least a minute of health and energy is waiting to be applied. */
    public function regenDue(Character $c): bool
    {
        return $c->regen_at === null || now()->getTimestamp() - $c->regen_at->getTimestamp() >= 60;
    }

    /** Fresh, regenerated, locked-and-released view of a character for reading. */
    public function refresh(Character $c): Character
    {
        return $this->locked($c, fn (Character $locked) => $this->regen($locked))->load('user', 'equipped.item');
    }

    public function touch(Character $c): void
    {
        if ($c->last_seen_at === null || $c->last_seen_at->lt(now()->subMinute())) {
            Character::whereKey($c->id)->update(['last_seen_at' => now()]);
        }
    }

    /** Adds experience, handling any number of level-ups. Call inside locked(). */
    public function addExp(Character $c, int $xp, ?BattleLog $log = null): void
    {
        if ($xp <= 0) {
            return;
        }
        $log?->add('xp', number_format($xp).' experience gained.', ['xp' => $xp]);
        app(DailyBoardService::class)->addXp($c, $xp);
        $exp = $c->exp + $xp;
        $level = $c->level;
        $cap = config('game.level_cap');
        while ($level < $cap && $exp >= Balance::xpForLevel($level)) {
            $exp -= Balance::xpForLevel($level);
            $level++;
        }
        $gained = $level - $c->level;
        $c->exp = $exp;
        $c->level = $level;
        if ($gained > 0) {
            // Full health, but only a top-up of energy: levelling doesn't pay for the next level's fights.
            $c->hp = $c->effectiveMaxHp();
            $before = (int) $c->energy;
            $c->energy = min($c->max_energy, $before + (int) ceil($c->max_energy * config('game.leveling.level_up_energy_pct') / 100) * $gained);
            $bonus = $c->energy - $before;
            $log?->add('level_up', "Level up! You are now level $level. Health fully restored".($bonus > 0 ? " and +$bonus energy" : '').'.', ['level' => $level, 'energy' => $bonus]);
        }
    }

    public function claimDaily(Character $c): array
    {
        return $this->locked($c, function (Character $c) {
            if (! $c->dailyAvailable()) {
                throw new GameException('You have already claimed today\'s reward. Come back tomorrow (UTC).');
            }
            $gold = config('game.daily.gold');
            $silver = config('game.daily.silver_per_level') * $c->level + config('game.daily.silver_base');
            $c->gold += $gold;
            $c->silver += $silver;
            $c->daily_claimed_on = now()->utc()->toDateString();
            $c->save();

            return ['gold' => $gold, 'silver' => $silver];
        });
    }

    public function train(Character $c, string $stat): array
    {
        $def = config("game.train.$stat") ?? throw new GameException('Unknown stat.');

        return $this->locked($c, function (Character $c) use ($stat, $def) {
            if ($why = $c->expeditionBlock('train')) {
                throw new GameException($why);
            }
            $current = (int) $c->{$stat};
            if ($current + $def['step'] > Balance::trainCap($stat, $c->level)) {
                throw new GameException('You need more levels before the Sensei will train that further.');
            }
            [$cost, $currency] = Balance::trainPrice($stat, $current);
            if ($c->{$currency} < $cost) {
                throw new GameException('You cannot afford that ('.number_format($cost)." $currency).");
            }
            $c->{$currency} -= $cost;
            $c->{$stat} = $current + $def['step'];
            $c->save();

            return ['stat' => $stat, 'value' => $c->{$stat}, 'cost' => $cost, 'currency' => $currency];
        });
    }

    /** Training options with current value, cap and next cost. */
    public function trainingOptions(Character $c): array
    {
        $out = [];
        foreach (config('game.train') as $stat => $def) {
            $current = (int) $c->{$stat};
            $cap = Balance::trainCap($stat, $c->level);
            [$cost, $currency] = Balance::trainPrice($stat, $current);
            $out[] = [
                'stat' => $stat,
                'label' => $def['label'],
                'step' => $def['step'],
                'current' => $current,
                'cap' => $cap,
                'maxed' => $current + $def['step'] > $cap,
                'level' => Balance::trainLevel($stat, $current),
                'cost' => $cost,
                'currency' => $currency,
            ];
        }

        return $out;
    }
}
