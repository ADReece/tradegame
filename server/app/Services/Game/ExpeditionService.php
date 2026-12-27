<?php

namespace App\Services\Game;

use App\Game\Balance;
use App\Game\BattleLog;
use App\Game\GameException;
use App\Models\Character;
use App\Models\Encounter;
use App\Models\Expedition;
use App\Models\Item;
use App\Models\PendingAttack;

/**
 * Expeditions: the character sets off for one of the pet mission lengths,
 * paying gold (or its worth in silver) by the hour. While away they can't
 * hunt, raid, attack, counter or train, and nobody can attack them; the
 * economy stays open. Back home they collect reagents, silver, experience
 * and, on long trips, sometimes a crate. Rules in config game.expeditions.
 */
class ExpeditionService
{
    public function __construct(
        private readonly Balance $balance,
        private readonly CharacterService $characters,
        private readonly InventoryService $inventory,
        private readonly AlchemyService $alchemy,
        private readonly MarketService $market,
    ) {}

    /** @return list<int> the lengths (minutes) on offer: the same as pet missions */
    public static function durations(): array
    {
        return config('game.pets.mission_minutes');
    }

    /** Discount (%) on an expedition of $minutes. */
    public static function discountPct(int $minutes): int
    {
        return (int) (config('game.expeditions.discount_pct')[$minutes] ?? 0);
    }

    /** Gold an expedition of $minutes costs. */
    public static function goldCost(int $minutes): int
    {
        return (int) ceil(config('game.expeditions.gold_per_hour') * $minutes / 60 * (100 - self::discountPct($minutes)) / 100);
    }

    /** The same in silver, at the exchange's current fair price for gold. */
    public function silverCost(int $minutes): int
    {
        return self::goldCost($minutes) * $this->market->fairPrice();
    }

    /** The expedition $c is on, or back from but hasn't collected. */
    public function current(Character $c): ?Expedition
    {
        return Expedition::where('character_id', $c->id)->where('status', 'away')->latest('id')->first();
    }

    /** Why $c can't set off right now, or null. Call with the character locked for a definite answer. */
    public function cannotStart(Character $c): ?string
    {
        if ($c->onExpedition()) {
            return 'You are already on an expedition.';
        }
        if ($c->encounter_id && Encounter::find($c->encounter_id)?->isLive()) {
            return 'You are in the middle of a hunt. Finish the fight or flee first.';
        }
        if (PendingAttack::open()->where(fn ($q) => $q->where('attacker_id', $c->id)->orWhere('defender_id', $c->id))->exists()) {
            return 'You are in the middle of a fight. Wait a few seconds for it to finish.';
        }

        return null;
    }

    public function view(Character $c): array
    {
        $c = $c->fresh();
        $price = $this->market->fairPrice();
        $current = $this->current($c);

        return [
            'durations' => array_map(fn (int $m) => [
                'minutes' => $m,
                'gold' => self::goldCost($m),
                'silver' => self::goldCost($m) * $price,
                'discount_pct' => self::discountPct($m),
                'crate_pct' => $this->cratePct($m),
            ], self::durations()),
            'gold_per_hour' => (int) config('game.expeditions.gold_per_hour'),
            'gold_price' => $price,
            'current' => $current ? $this->present($current) : null,
            'recent' => Expedition::where('character_id', $c->id)->where('status', '!=', 'away')->latest('id')->limit(5)->get()->map(fn ($e) => $this->present($e))->all(),
            'cannot_start' => $current ? ($current->isBack() ? 'Collect your last expedition first.' : 'You are already on an expedition.') : $this->cannotStart($c),
            'recall_pct' => (int) config('game.expeditions.recall_pct'),
            'reagent_tier' => AlchemyService::tierFor((int) $c->level),
        ];
    }

    public function present(Expedition $e): array
    {
        return [
            'id' => $e->id,
            'minutes' => $e->minutes,
            'currency' => $e->currency,
            'cost' => (int) $e->cost,
            'started_at' => $e->created_at?->toIso8601String(),
            'ends_at' => $e->ends_at->toIso8601String(),
            'status' => $e->status === 'away' ? ($e->isBack() ? 'back' : 'away') : $e->status,
            'rewards' => $e->rewards,
        ];
    }

    /**
     * Sets off on an expedition of $minutes, paying in $currency ('gold' or
     * 'silver'). An earlier expedition that is back is collected first.
     */
    public function start(Character $character, int $minutes, string $currency, BattleLog $log): Expedition
    {
        if (! in_array($minutes, self::durations(), true)) {
            throw new GameException('Choose an expedition length from the list.');
        }
        if (! in_array($currency, ['gold', 'silver'], true)) {
            throw new GameException('Pay in gold or silver.');
        }

        return $this->characters->locked($character, function (Character $c) use ($minutes, $currency, $log) {
            if (($prev = $this->current($c)) && $prev->isBack()) {
                $this->finish($c, $prev, false, $log);
            }
            if ($why = $this->cannotStart($c)) {
                throw new GameException($why);
            }
            $cost = $currency === 'gold' ? self::goldCost($minutes) : $this->silverCost($minutes);
            if ($c->{$currency} < $cost) {
                throw new GameException('That expedition costs '.number_format($cost)." $currency.");
            }
            $c->{$currency} -= $cost;
            $ends = now()->addMinutes($minutes);
            $c->expedition_until = $ends;
            $c->last_seen_at = now();
            $c->save();
            $log->add('expedition', 'You set off on a '.Item::minutesLabel($minutes).' expedition for '.number_format($cost)." $currency. You are safe from attack until you return.", ['minutes' => $minutes, 'cost' => $cost, 'currency' => $currency]);

            return Expedition::create(['character_id' => $c->id, 'minutes' => $minutes, 'currency' => $currency, 'cost' => $cost, 'ends_at' => $ends, 'status' => 'away']);
        });
    }

    /**
     * Comes home: collects an expedition that is back, or with $early cuts one
     * short (no refund; recall_pct% of what was found so far).
     *
     * @return array the rewards
     */
    public function comeHome(Character $character, bool $early, BattleLog $log): array
    {
        return $this->characters->locked($character, function (Character $c) use ($early, $log) {
            $e = $this->current($c) ?? throw new GameException('You are not on an expedition.');
            if (! $e->isBack() && ! $early) {
                throw new GameException('You are not back yet. Come home early if you need to (you keep only part of what you found).');
            }

            return $this->finish($c, $e, ! $e->isBack(), $log);
        });
    }

    /** Pays out $e to $c (locked) and frees them. */
    private function finish(Character $c, Expedition $e, bool $recalled, BattleLog $log): array
    {
        $e = Expedition::lockForUpdate()->find($e->id);
        if ($e->status !== 'away') {
            throw new GameException('That expedition is already over.');
        }
        $elapsed = $recalled ? max(0, intdiv(now()->getTimestamp() - $e->created_at->getTimestamp(), 60)) : (int) $e->minutes;
        $r = $this->rewards((int) $c->level, min($elapsed, (int) $e->minutes), $recalled ? (int) config('game.expeditions.recall_pct') : 100);

        $c->silver += $r['silver'];
        foreach ($r['items'] as $id => $qty) {
            $this->inventory->give($c, (int) $id, $qty);
        }
        $c->expedition_until = null;
        $c->last_seen_at = now();
        $this->characters->addExp($c, $r['xp'], $log);
        $c->save();
        $r['item_names'] = Item::whereIn('id', array_keys($r['items']))->pluck('name', 'id')->all();
        $e->update(['status' => $recalled ? 'recalled' : 'returned', 'returned_at' => now(), 'rewards' => $r]);

        $found = array_map(fn ($id, $q) => ($q > 1 ? "{$q}× " : '').($r['item_names'][$id] ?? 'something'), array_keys($r['items']), $r['items']);
        $log->add('expedition_home', ($recalled ? 'You cut your expedition short and head home' : 'You are home from your expedition').' with '.number_format($r['silver']).' silver'.($found ? ', '.implode(', ', $found) : '').'.', ['silver' => $r['silver'], 'xp' => $r['xp'], 'recalled' => $recalled]);

        return $r + ['recalled' => $recalled, 'minutes' => $elapsed];
    }

    /** Chance (%) of a crate on an expedition of $minutes. */
    private function cratePct(int $minutes): int
    {
        $pct = 0;
        foreach (config('game.expeditions.crate_pct') as $from => $p) {
            if ($minutes >= $from) {
                $pct = (int) $p;
            }
        }

        return $pct;
    }

    /**
     * What $minutes away finds for a character of $level, with $sharePct% of
     * it kept (100 normally; less when cut short, and then no crate).
     *
     * @return array{silver:int, xp:int, items:array<int,int>}
     */
    public function rewards(int $level, int $minutes, int $sharePct = 100): array
    {
        $cfg = config('game.expeditions');
        $rng = $this->balance->rng();
        $h = $minutes / 60;
        $keep = $sharePct / 100;
        $items = [];
        $finds = (int) floor($cfg['gathers_per_hour'] * $h * $keep);
        $boost = 1 + $cfg['rare_boost_per_hour'] * $h;
        for ($i = 0; $i < $finds; $i++) {
            if ($key = $this->alchemy->gather($level, true, $minutes, $boost)) {
                $id = Item::idByKey($key);
                $rarity = (int) config("game.alchemy.reagents.$key.rarity");
                $items[$id] = ($items[$id] ?? 0) + ($rarity <= 2 ? $rng->int(1, 2) : 1);
            }
        }
        if ($sharePct >= 100 && ($pct = $this->cratePct($minutes)) && $rng->int(1, 100) <= $pct) {
            $id = Item::idByKey(config('game.crate_tiers.'.Balance::crateTierForLevel($level).'.key'));
            $items[$id] = ($items[$id] ?? 0) + 1;
        }
        $silver = (int) round(($cfg['silver_base'] + $cfg['silver_per_level'] * $level) * $h ** $cfg['silver_pow'] * $keep * $rng->int(90, 110) / 100);
        $xp = (int) round(Balance::xpForLevel($level) * $cfg['xp_pct_per_hour'] / 100 * $h * $keep);

        return ['silver' => $silver, 'xp' => $xp, 'items' => $items];
    }
}
