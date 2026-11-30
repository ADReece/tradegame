<?php

namespace App\Services\Game;

use App\Enums\Slot;
use App\Game\Balance;
use App\Game\BattleLog;
use App\Game\Combatant;
use App\Game\GameException;
use App\Models\Character;
use App\Models\Enemy;
use App\Models\Item;

class HuntService
{
    public function __construct(
        private readonly Balance $balance,
        private readonly CharacterService $characters,
        private readonly InventoryService $inventory,
    ) {}

    public function energyCost(array $effects, bool $won): int
    {
        $base = config($won ? 'game.energy.hunt_win' : 'game.energy.hunt_loss');

        return max(1, $base - (int) ($effects['hunt_energy'] ?? 0));
    }

    /** Fights simulated to estimate the odds shown before a hunt. */
    public const SIMULATIONS = 200;

    /**
     * Picks an enemy for a hunt at this level. The rarity roll caps how rare
     * it can be: anything near your level up to that rarity may turn up.
     */
    public function selectEnemy(int $level): Enemy
    {
        [$lo, $hi] = Balance::huntLevelWindow($level);
        $rarity = $this->balance->rollHuntRarity();

        return Enemy::where('is_boss', false)->whereBetween('level', [$lo, $hi])->where('rarity', '<=', $rarity)->inRandomOrder()->first()
            ?? Enemy::where('is_boss', false)->orderByRaw('ABS(level - ?)', [$level])->orderBy('rarity')->firstOrFail();
    }

    /** Why $c cannot start a fight right now, or null. */
    private function cannotFight(Character $c): ?string
    {
        if ($c->hp <= 0) {
            return 'You are unconscious. Wait for your health to recover or drink a potion.';
        }
        if ($c->energy < $this->energyCost($c->combatant()->effects, true)) {
            return 'You are too tired to fight. Rest a while or drink an energy potion.';
        }

        return null;
    }

    /**
     * Searches the wilds. Finding something is free; you then choose to fight
     * it or flee. Searching again shows the same enemy until you do.
     */
    public function search(Character $character): array
    {
        return $this->characters->locked($character, function (Character $c) {
            $this->characters->regen($c);
            if (! $c->hunt_enemy_id || ! Enemy::whereKey($c->hunt_enemy_id)->exists()) {
                if ($why = $this->cannotFight($c)) {
                    throw new GameException($why);
                }
                $c->hunt_enemy_id = $this->selectEnemy($c->level)->id;
                $c->save();
            }

            return $this->encounter($c);
        });
    }

    /** The enemy you are facing with your odds against it, or null. */
    public function current(Character $character): ?array
    {
        $c = $this->characters->refresh($character);

        return $c->hunt_enemy_id && Enemy::whereKey($c->hunt_enemy_id)->exists() ? $this->encounter($c) : null;
    }

    private function encounter(Character $c): array
    {
        $enemy = Enemy::findOrFail($c->hunt_enemy_id);
        $me = $c->combatant();
        $counts = ['win' => 0, 'loss' => 0, 'draw' => 0];
        $rounds = 0;
        for ($i = 0; $i < self::SIMULATIONS; $i++) {
            $r = $this->battle(clone $me, $enemy->combatant(), $enemy->name);
            $counts[$r['outcome']]++;
            $rounds += $r['rounds'];
        }
        $pct = fn (int $n) => (int) round($n * 100 / self::SIMULATIONS);

        return [
            'enemy' => $enemy,
            'odds' => ['win' => $pct($counts['win']), 'loss' => $pct($counts['loss']), 'draw' => $pct($counts['draw']), 'average_rounds' => round($rounds / self::SIMULATIONS, 1), 'simulations' => self::SIMULATIONS],
            'energy' => ['win' => $this->energyCost($me->effects, true), 'loss' => $this->energyCost($me->effects, false), 'draw' => config('game.energy.search'), 'flee' => config('game.energy.search')],
            'can_fight' => $this->cannotFight($c) === null,
            'reason' => $this->cannotFight($c),
        ];
    }

    /** Walks away from the enemy you found, for a little energy. */
    public function flee(Character $character): Enemy
    {
        return $this->characters->locked($character, function (Character $c) {
            $this->characters->regen($c);
            $enemy = $c->hunt_enemy_id ? Enemy::find($c->hunt_enemy_id) : null;
            if (! $enemy) {
                throw new GameException('You are not facing anything. Search the wilds first.');
            }
            $cost = config('game.energy.search');
            if ($c->energy < $cost) {
                throw new GameException("You need $cost energy to slip away. Rest a while or drink an energy potion.");
            }
            $c->energy -= $cost;
            $c->hunt_enemy_id = null;
            $c->last_seen_at = now();
            $c->save();

            return $enemy;
        });
    }

    /**
     * One fight (mutates both combatants' hp). The same rules run for real
     * hunts and for the odds simulations.
     *
     * @return array{outcome:string, rounds:int}
     */
    private function battle(Combatant $me, Combatant $foe, string $name, ?BattleLog $log = null): array
    {
        $round = 0;
        $lifesteal = $me->effect('lifesteal_pct');
        while ($me->hp > 0 && $foe->hp > 0 && $round < config('game.max_rounds')) {
            $round++;
            $hit = $this->balance->rollDamage($me, $foe);
            $foe->hp -= $hit->damage;
            $healed = 0;
            if ($lifesteal > 0 && $hit->damage > 0) {
                $healed = (int) ceil($hit->damage * $lifesteal / 100);
                $me->hp = min($me->maxHp, $me->hp + $healed);
            }
            $data = ['round' => $round, 'damage' => $hit->damage, 'crit' => $hit->crit, 'healed' => $healed];
            if ($foe->hp <= 0) {
                $log?->add('player_hit', "You hit for {$hit->damage}".($hit->crit ? ' (critical!)' : '').". The {$name} falls.", $data + ['enemy_hp' => 0, 'player_hp' => $me->hp]);
                break;
            }
            $back = $this->balance->rollDamage($foe, $me);
            $me->hp -= $back->damage;
            $log?->add('round', "You hit for {$hit->damage}".($hit->crit ? ' (critical!)' : '').'. '
                .($back->dodged ? "The {$name} swings and you dodge." : "The {$name} hits you for {$back->damage}."),
                $data + ['taken' => $back->damage, 'dodged' => $back->dodged, 'player_hp' => max(0, $me->hp), 'enemy_hp' => max(0, $foe->hp)]);
        }

        return ['outcome' => $foe->hp <= 0 ? 'win' : ($me->hp <= 0 ? 'loss' : 'draw'), 'rounds' => $round];
    }

    /**
     * Fights the enemy you found with search(). Returns the outcome, the
     * enemy, rewards and the round-by-round log.
     */
    public function fight(Character $character): array
    {
        return $this->characters->locked($character, function (Character $c) {
            $this->characters->regen($c);
            $enemy = $c->hunt_enemy_id ? Enemy::find($c->hunt_enemy_id) : null;
            if (! $enemy) {
                throw new GameException('You are not facing anything. Search the wilds first.');
            }
            if ($why = $this->cannotFight($c)) {
                throw new GameException($why);
            }

            $me = $c->combatant();
            $foe = $enemy->combatant();
            $log = new BattleLog;
            $log->add('start', "You engage the {$enemy->name} (level {$enemy->level}, ".number_format($enemy->hp).' HP).', ['enemy_id' => $enemy->id]);
            ['outcome' => $outcome, 'rounds' => $round] = $this->battle($me, $foe, $enemy->name, $log);

            $c->hp = max(0, $me->hp);
            $c->hunt_enemy_id = null;
            $rewards = ['silver' => 0, 'xp' => 0, 'items' => []];

            if ($outcome === 'win') {
                $log->add('win', "Victory! You defeated the {$enemy->name} in $round ".($round === 1 ? 'round' : 'rounds').'.');
                $silver = $this->balance->enemySilver($enemy->level, $enemy->rarity);
                if ($this->balance->rng()->int(1, 100) === 100) {
                    $silver *= 20;
                    $log->add('jackpot', "Jackpot! The {$enemy->name} was carrying a fortune.");
                }
                $silver = (int) round($silver * (1 + $me->effect('silver_pct') / 100));
                $xp = (int) round($enemy->xp() * (1 + $me->effect('xp_pct') / 100));
                $c->silver += $silver;
                $log->add('silver', number_format($silver).' silver gained.', ['silver' => $silver]);
                $this->characters->addExp($c, $xp, $log);
                $rewards = ['silver' => $silver, 'xp' => $xp, 'items' => $this->loot($c, $enemy, $me->effects, $log)];
                $c->energy = max(0, $c->energy - $this->energyCost($me->effects, true));
            } elseif ($outcome === 'loss') {
                $log->add('loss', "Defeat. The {$enemy->name} leaves you for dead. You limp away with nothing.");
                $c->energy = max(0, $c->energy - $this->energyCost($me->effects, false));
            } else {
                $log->add('draw', "The {$enemy->name} breaks off and escapes into the wilds.");
                $c->energy = max(0, $c->energy - config('game.energy.search'));
            }
            $c->last_seen_at = now();
            $c->save();

            return ['outcome' => $outcome, 'enemy' => $enemy, 'rounds' => $round, 'rewards' => $rewards, 'log' => $log];
        });
    }

    /**
     * Searches and fights straight away, whatever turns up. Used by bots and
     * tests; players see what they found first.
     */
    public function hunt(Character $character): array
    {
        $this->search($character);

        return $this->fight($character);
    }

    /** Rolls and grants loot after a win. Returns [item_id => qty]. */
    private function loot(Character $c, Enemy $enemy, array $effects, BattleLog $log): array
    {
        $got = [];
        $grant = function (Item $item, string $message, string $type = 'loot') use ($c, $log, &$got) {
            $this->inventory->give($c, $item->id);
            $got[$item->id] = ($got[$item->id] ?? 0) + 1;
            $log->add($type, $message, ['item_id' => $item->id, 'rarity' => $item->rarity]);
        };

        if ($this->balance->chance(Balance::lootChance($enemy->rarity, (int) ($effects['loot_pct'] ?? 0)))) {
            $count = $this->balance->lootCount($enemy->rarity);
            for ($i = 0; $i < $count; $i++) {
                if ($item = $this->pickDrop($this->balance->rollDropRarity($enemy->rarity), $enemy->level)) {
                    $grant($item, "The {$enemy->name} drops {$item->name}!");
                }
            }
        }
        if ($this->balance->percent(12)) {
            $key = $this->balance->percent(60) ? 'potion_hp' : 'potion_energy';
            if ($enemy->level >= 30 && $this->balance->percent(50)) {
                $key .= '_greater';
            }
            if ($item = Item::byKey($key)) {
                $grant($item, "You find {$item->name} among the remains.");
            }
        }
        if ($this->balance->chance(Balance::crateChance($enemy->rarity, (int) ($effects['crate_pct'] ?? 0)))) {
            $tier = Balance::crateTierForLevel($enemy->level);
            if ($item = Item::byKey(config("game.crate_tiers.$tier.key"))) {
                $grant($item, "A crate! The {$enemy->name} was guarding a {$item->name}.", 'crate');
            }
        }

        return $got;
    }

    private function pickDrop(int $rarity, int $level): ?Item
    {
        $slots = [Slot::Weapon->value, Slot::Shield->value, Slot::Armour->value, Slot::Pet->value, Slot::Trinket->value];
        for ($r = $rarity; $r >= 1; $r--) {
            foreach ([[3, 2], [6, 4], [12, 8]] as [$down, $up]) {
                $item = Item::where('source', 'drop')->where('rarity', $r)->whereIn('slot', $slots)
                    ->whereBetween('level_req', [max(1, $level - $down), $level + $up])->inRandomOrder()->first();
                if ($item) {
                    return $item;
                }
            }
        }

        return null;
    }
}
