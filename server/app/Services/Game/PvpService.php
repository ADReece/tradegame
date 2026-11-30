<?php

namespace App\Services\Game;

use App\Game\Balance;
use App\Game\BattleLog;
use App\Game\GameException;
use App\Models\AttackLog;
use App\Models\Character;

/** Blood Ranks: player-versus-player attacks. */
class PvpService
{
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
            $them = $d->combatant();
            $them = $them->withDef((int) round($them->def * (config('game.pvp.defender_def_bonus') + $them->effect('pvp_def_pct') / 100)));
            $them->hp = max(1, $them->hp);
            $log = new BattleLog;
            $log->add('start', "You charge at {$d->name()} (level {$d->level}).", ['defender_id' => $d->id]);

            $aTaken = $dTaken = $round = 0;
            while ($me->hp > 0 && $them->hp > 0 && $round < config('game.pvp_max_rounds')) {
                $round++;
                $hit = $this->balance->rollDamage($me, $them);
                $them->hp -= $hit->damage;
                $dTaken += $hit->damage;
                $data = ['round' => $round, 'damage' => $hit->damage, 'crit' => $hit->crit];
                if ($them->hp <= 0) {
                    $log->add('player_hit', "You hit for {$hit->damage}".($hit->crit ? ' (critical!)' : '').". {$d->name()} goes down.", $data);
                    break;
                }
                $back = $this->balance->rollDamage($them, $me);
                $me->hp -= $back->damage;
                $aTaken += $back->damage;
                $log->add('round', "You hit for {$hit->damage}".($hit->crit ? ' (critical!)' : '').'. '
                    .($back->dodged ? "{$d->name()} swings and you dodge." : "{$d->name()} hits you for {$back->damage}."),
                    $data + ['taken' => $back->damage, 'dodged' => $back->dodged, 'player_hp' => max(0, $me->hp), 'enemy_hp' => max(0, $them->hp)]);
            }

            $a->energy -= config('game.energy.pvp');
            $a->hp = max(0, $me->hp);
            $d->hp = max(0, $them->hp);
            $silver = 0;
            $delta = 0;
            $winner = null;

            if ($them->hp <= 0) {
                $outcome = 'win';
                $winner = $a;
                $silver = (int) round($d->silver * (config('game.pvp.pillage_pct') + $me->effect('pillage_pct') / 100));
                $delta = Balance::ratingDelta($a->rating, $d->rating);
                $a->silver += $silver;
                $d->silver = max(0, $d->silver - $silver);
                $a->rating += $delta;
                $d->rating -= $delta;
                $d->shield_until = now()->addSeconds(config('game.pvp.shield_seconds'));
                $log->add('win', "Victory! You overpowered {$d->name()} and took ".number_format($silver)." silver. +$delta rating. {$d->name()} is shielded for an hour.", ['silver' => $silver, 'rating' => $delta]);
            } elseif ($me->hp <= 0) {
                $outcome = 'loss';
                $winner = $d;
                $silver = (int) round($a->silver * config('game.pvp.pillage_pct'));
                $delta = Balance::ratingDelta($d->rating, $a->rating);
                $a->silver = max(0, $a->silver - $silver);
                $d->silver += $silver;
                $a->rating -= $delta;
                $d->rating += $delta;
                $log->add('loss', "Defeat. {$d->name()} beat you back and took ".number_format($silver)." silver. -$delta rating.", ['silver' => $silver, 'rating' => -$delta]);
            } else {
                $outcome = 'draw';
                $log->add('draw', 'Neither of you could land the final blow. A draw.');
            }
            $a->last_seen_at = now();
            $a->save();
            $d->save();

            AttackLog::create([
                'attacker_id' => $a->id, 'defender_id' => $d->id, 'winner_id' => $winner?->id,
                'attacker_damage_taken' => $aTaken, 'defender_damage_taken' => $dTaken,
                'silver' => $silver, 'rating_change' => $delta,
            ]);

            return ['outcome' => $outcome, 'defender' => $d, 'silver' => $silver, 'rating_change' => $outcome === 'loss' ? -$delta : $delta, 'log' => $log];
        });
    }
}
