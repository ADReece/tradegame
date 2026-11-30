<?php

namespace App\Services\Game;

use App\Game\Balance;
use App\Game\BattleLog;
use App\Game\Combatant;
use App\Game\GameException;
use App\Models\AttackLog;
use App\Models\Character;

/** Blood Ranks: player-versus-player attacks. */
class PvpService
{
    /** Fights simulated to estimate the odds shown before attacking. */
    public const PREVIEW_SIMULATIONS = 200;

    public function __construct(
        private readonly Balance $balance,
        private readonly CharacterService $characters,
    ) {}

    /** Why $a cannot attack $d right now, or null. */
    public function cannotAttack(Character $a, Character $d): ?string
    {
        if ($a->id === $d->id) {
            return 'You cannot attack yourself.';
        }
        if ($d->isShielded()) {
            return "{$d->name()} is shielded and cannot be attacked right now.";
        }
        if (abs($a->level - $d->level) > config('game.pvp.level_range')) {
            return $a->level > $d->level ? 'That player is too far below your level.' : 'That player is too far above your level.';
        }
        if ($a->energy < config('game.energy.pvp')) {
            return 'You need '.config('game.energy.pvp').' energy to attack another player.';
        }
        if ($a->hp < ceil($a->effectiveMaxHp() * config('game.pvp.min_hp_pct') / 100)) {
            return 'You need at least '.config('game.pvp.min_hp_pct').'% health to attack.';
        }

        return null;
    }

    /** The defender as they fight: dug in, with their defence bonus applied, and never at 0 HP. */
    private function defenderCombatant(Character $d): Combatant
    {
        $them = $d->combatant();
        $them = $them->withDef((int) round($them->def * (config('game.pvp.defender_def_bonus') + $them->effect('pvp_def_pct') / 100)));
        $them->hp = max(1, $them->hp);

        return $them;
    }

    /**
     * One fight between two combatants (mutates their hp). The same rules run
     * for real attacks and for the preview's simulations.
     *
     * @return array{outcome:string, rounds:int, attacker_taken:int, defender_taken:int}
     */
    private function fight(Combatant $me, Combatant $them, ?BattleLog $log = null): array
    {
        $aTaken = $dTaken = $round = 0;
        while ($me->hp > 0 && $them->hp > 0 && $round < config('game.pvp_max_rounds')) {
            $round++;
            $hit = $this->balance->rollDamage($me, $them);
            $them->hp -= $hit->damage;
            $dTaken += $hit->damage;
            $data = ['round' => $round, 'damage' => $hit->damage, 'crit' => $hit->crit];
            if ($them->hp <= 0) {
                $log?->add('player_hit', "You hit for {$hit->damage}".($hit->crit ? ' (critical!)' : '').". {$them->name} goes down.", $data);
                break;
            }
            $back = $this->balance->rollDamage($them, $me);
            $me->hp -= $back->damage;
            $aTaken += $back->damage;
            $log?->add('round', "You hit for {$hit->damage}".($hit->crit ? ' (critical!)' : '').'. '
                .($back->dodged ? "{$them->name} swings and you dodge." : "{$them->name} hits you for {$back->damage}."),
                $data + ['taken' => $back->damage, 'dodged' => $back->dodged, 'player_hp' => max(0, $me->hp), 'enemy_hp' => max(0, $them->hp)]);
        }
        $outcome = $them->hp <= 0 ? 'win' : ($me->hp <= 0 ? 'loss' : 'draw');

        return ['outcome' => $outcome, 'rounds' => $round, 'attacker_taken' => $aTaken, 'defender_taken' => $dTaken];
    }

    /** Silver and rating at stake either way. */
    private function stakes(Character $a, Character $d, int $pillagePct): array
    {
        return [
            'win' => ['silver' => (int) round($d->silver * (config('game.pvp.pillage_pct') + $pillagePct / 100)), 'rating' => Balance::ratingDelta($a->rating, $d->rating)],
            'loss' => ['silver' => -(int) round($a->silver * config('game.pvp.pillage_pct')), 'rating' => -Balance::ratingDelta($d->rating, $a->rating)],
        ];
    }

    /**
     * Everything to decide whether to attack: both fighters' stats and gear,
     * what is at stake, and the odds from simulating the fight. Changes nothing.
     */
    public function preview(Character $attacker, Character $defender): array
    {
        $a = $this->characters->refresh($attacker);
        $d = $this->characters->refresh($defender);
        $me = $a->combatant();
        $counts = ['win' => 0, 'loss' => 0, 'draw' => 0];
        $rounds = 0;
        for ($i = 0; $i < self::PREVIEW_SIMULATIONS; $i++) {
            $r = $this->fight(clone $me, $this->defenderCombatant($d));
            $counts[$r['outcome']]++;
            $rounds += $r['rounds'];
        }
        $pct = fn (int $n) => (int) round($n * 100 / self::PREVIEW_SIMULATIONS);

        return [
            'attacker' => $a,
            'defender' => $d,
            'defender_fighting_def' => $this->defenderCombatant($d)->def,
            'odds' => ['win' => $pct($counts['win']), 'loss' => $pct($counts['loss']), 'draw' => $pct($counts['draw']), 'average_rounds' => round($rounds / self::PREVIEW_SIMULATIONS, 1), 'simulations' => self::PREVIEW_SIMULATIONS],
            'stakes' => $this->stakes($a, $d, $me->effect('pillage_pct')),
            'energy_cost' => config('game.energy.pvp'),
            'can_attack' => $this->cannotAttack($a, $d) === null,
            'reason' => $this->cannotAttack($a, $d),
        ];
    }

    public function attack(Character $attacker, Character $defender): array
    {
        return $this->characters->lockedPair($attacker->id, $defender->id, function (Character $a, Character $d) {
            $a->load('user');
            $d->load('user');
            $this->characters->regen($a);
            $this->characters->regen($d);
            if ($why = $this->cannotAttack($a, $d)) {
                throw new GameException($why);
            }

            $me = $a->combatant();
            $them = $this->defenderCombatant($d);
            $stakes = $this->stakes($a, $d, $me->effect('pillage_pct'));
            $log = new BattleLog;
            $log->add('start', "You charge at {$d->name()} (level {$d->level}).", ['defender_id' => $d->id]);
            $fight = $this->fight($me, $them, $log);

            $a->energy -= config('game.energy.pvp');
            $a->hp = max(0, $me->hp);
            $d->hp = max(0, $them->hp);
            $silver = $delta = 0;
            $winner = null;
            $outcome = $fight['outcome'];

            if ($outcome === 'win') {
                $winner = $a;
                $silver = $stakes['win']['silver'];
                $delta = $stakes['win']['rating'];
                $a->silver += $silver;
                $d->silver = max(0, $d->silver - $silver);
                $a->rating += $delta;
                $d->rating -= $delta;
                $d->shield_until = now()->addSeconds(config('game.pvp.shield_seconds'));
                $log->add('win', "Victory! You overpowered {$d->name()} and took ".number_format($silver)." silver. +$delta rating. {$d->name()} is shielded for an hour.", ['silver' => $silver, 'rating' => $delta]);
            } elseif ($outcome === 'loss') {
                $winner = $d;
                $silver = -$stakes['loss']['silver'];
                $delta = -$stakes['loss']['rating'];
                $a->silver = max(0, $a->silver - $silver);
                $d->silver += $silver;
                $a->rating -= $delta;
                $d->rating += $delta;
                $log->add('loss', "Defeat. {$d->name()} beat you back and took ".number_format($silver)." silver. -$delta rating.", ['silver' => $silver, 'rating' => -$delta]);
            } else {
                $log->add('draw', 'Neither of you could land the final blow. A draw.');
            }
            $a->last_seen_at = now();
            $a->save();
            $d->save();

            AttackLog::create([
                'attacker_id' => $a->id, 'defender_id' => $d->id, 'winner_id' => $winner?->id,
                'attacker_damage_taken' => $fight['attacker_taken'], 'defender_damage_taken' => $fight['defender_taken'],
                'silver' => $silver, 'rating_change' => $delta,
            ]);

            return ['outcome' => $outcome, 'defender' => $d, 'silver' => $silver, 'rating_change' => $outcome === 'loss' ? -$delta : $delta, 'log' => $log];
        });
    }
}
