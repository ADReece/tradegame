<?php

namespace App\Services\Game;

use App\Enums\Slot;
use App\Game\Balance;
use App\Game\BattleLog;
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

    /** Picks an enemy for a hunt at this level. */
    public function selectEnemy(int $level): Enemy
    {
        [$lo, $hi] = Balance::huntLevelWindow($level);
        $rarity = $this->balance->rollHuntRarity();
        $base = Enemy::where('is_boss', false)->whereBetween('level', [$lo, $hi]);

        return (clone $base)->where('rarity', $rarity)->inRandomOrder()->first()
            ?? (clone $base)->where('rarity', '<=', $rarity)->inRandomOrder()->first()
            ?? Enemy::where('is_boss', false)->orderByRaw('ABS(level - ?)', [$level])->inRandomOrder()->firstOrFail();
    }

    /**
     * Finds and fights an enemy. Returns the outcome, the enemy, rewards and
     * the round-by-round log.
     */
    public function hunt(Character $character): array
    {
        return $this->characters->locked($character, function (Character $c) {
            $this->characters->regen($c);
            $me = $c->combatant();
            if ($c->energy < $this->energyCost($me->effects, true)) {
                throw new GameException('You are too tired to fight. Rest a while or drink an energy potion.');
            }
            if ($c->hp <= 0) {
                throw new GameException('You are unconscious. Wait for your health to recover or drink a potion.');
            }

            $enemy = $this->selectEnemy($c->level);
            $foe = $enemy->combatant();
            $log = new BattleLog;
            $log->add('start', "You engage the {$enemy->name} (level {$enemy->level}, ".number_format($enemy->hp).' HP).', ['enemy_id' => $enemy->id]);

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
                    $log->add('player_hit', "You hit for {$hit->damage}".($hit->crit ? ' (critical!)' : '').". The {$enemy->name} falls.", $data + ['enemy_hp' => 0, 'player_hp' => $me->hp]);
                    break;
                }
                $back = $this->balance->rollDamage($foe, $me);
                $me->hp -= $back->damage;
                $log->add('round', "You hit for {$hit->damage}".($hit->crit ? ' (critical!)' : '').'. '
                    .($back->dodged ? "The {$enemy->name} swings and you dodge." : "The {$enemy->name} hits you for {$back->damage}."),
                    $data + ['taken' => $back->damage, 'dodged' => $back->dodged, 'player_hp' => max(0, $me->hp), 'enemy_hp' => max(0, $foe->hp)]);
            }

            $c->hp = max(0, $me->hp);
            $rewards = ['silver' => 0, 'xp' => 0, 'items' => []];

            if ($foe->hp <= 0) {
                $outcome = 'win';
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
            } elseif ($me->hp <= 0) {
                $outcome = 'loss';
                $log->add('loss', "Defeat. The {$enemy->name} leaves you for dead. You limp away with nothing.");
                $c->energy = max(0, $c->energy - $this->energyCost($me->effects, false));
            } else {
                $outcome = 'draw';
                $log->add('draw', "The {$enemy->name} breaks off and escapes into the wilds.");
                $c->energy = max(0, $c->energy - config('game.energy.search'));
            }
            $c->last_seen_at = now();
            $c->save();

            return ['outcome' => $outcome, 'enemy' => $enemy, 'rounds' => $round, 'rewards' => $rewards, 'log' => $log];
        });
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
