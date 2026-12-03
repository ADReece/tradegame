<?php

namespace App\Services\Game;

use App\Game\Mention;
use App\Events\PlayerAttacked;
use App\Game\Balance;
use App\Game\BattleLog;
use App\Game\Combatant;
use App\Game\GameException;
use App\Game\Hit;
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
        private readonly ChatService $chat,
    ) {}

    /** The attack by $target on $me that $me can still take revenge for, if any. */
    public function openRevenge(Character $me, Character $target): ?AttackLog
    {
        return AttackLog::where('defender_id', $me->id)->where('attacker_id', $target->id)
            ->whereNull('revenged_at')->where('revenge_until', '>', now())
            ->latest('id')->first();
    }

    /**
     * Ids of everyone $me can still take revenge on, for checking a whole
     * list of players with one query.
     *
     * @return array<int, true>
     */
    public function openRevengeIds(Character $me): array
    {
        return AttackLog::where('defender_id', $me->id)->whereNull('revenged_at')->where('revenge_until', '>', now())
            ->distinct()->pluck('attacker_id')->flip()->map(fn () => true)->all();
    }

    /**
     * Why $a cannot attack $d right now, or null. Pass $revengeIds (from
     * openRevengeIds) when checking many players to skip a query per player.
     *
     * @param  array<int, true>|null  $revengeIds
     */
    public function cannotAttack(Character $a, Character $d, ?array $revengeIds = null): ?string
    {
        if ($a->id === $d->id) {
            return 'You cannot attack yourself.';
        }
        $revenge = fn () => $revengeIds !== null ? isset($revengeIds[$d->id]) : (bool) $this->openRevenge($a, $d);
        // Revenge works through a shield: they started it.
        if ($d->isShielded() && ! $revenge()) {
            return "{$d->name()} is shielded and cannot be attacked right now.";
        }
        // Attack anyone your level or higher; players below you only as a counterattack.
        if ($d->level < $a->level && ! $revenge()) {
            return 'That player is below your level. You can only counterattack them after they attack you.';
        }
        if ($a->energy < config('game.energy.pvp')) {
            return 'You need '.config('game.energy.pvp').' energy to attack another player.';
        }
        if ($a->hp < ceil($a->effectiveMaxHp() * config('game.pvp.min_hp_pct') / 100)) {
            return 'You need at least '.config('game.pvp.min_hp_pct').'% health to attack.';
        }

        return null;
    }

    /**
     * The defender as they fight: dug in, with their defence bonus applied, and
     * never at 0 HP. Someone taking revenge on them catches them without it.
     */
    private function defenderCombatant(Character $d, bool $revenge = false): Combatant
    {
        $them = $d->combatant();
        $bonus = $revenge ? 1.0 : config('game.pvp.defender_def_bonus');
        $them = $them->withDef((int) round($them->def * ($bonus + $them->effect('pvp_def_pct') / 100)));
        $them->hp = max(1, $them->hp);

        return $them;
    }

    /** The attacker as they fight; revenge lends them extra attack. */
    private function attackerCombatant(Character $a, bool $revenge = false): Combatant
    {
        $me = $a->combatant();

        return $revenge ? $me->withAtk((int) round($me->atk * (1 + config('game.pvp.revenge_atk_pct') / 100))) : $me;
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
        $maxRounds = config('game.pvp_max_rounds');
        while ($me->hp > 0 && $them->hp > 0 && $round < $maxRounds) {
            $round++;
            $hit = $this->balance->rollPvpAttack($me, $them);
            $them->hp -= $hit->damage;
            $dTaken += $hit->damage;
            // Their thorns throw part of your blow back at you.
            $spikes = Balance::thorns($them, $hit);
            $me->hp -= $spikes;
            $aTaken += $spikes;
            $yours = self::yourSwing($hit, $them->name).($spikes ? " Their thorns hit you for {$spikes}." : '');
            $data = ['round' => $round, 'damage' => $hit->damage, 'crit' => $hit->crit, 'result' => $hit->result, 'thorns_taken' => $spikes];
            if ($them->hp <= 0) {
                $log?->add('player_hit', "$yours {$them->name} goes down.", $data + ['player_hp' => max(0, $me->hp), 'enemy_hp' => 0]);
                break;
            }
            if ($me->hp <= 0) {
                $log?->add('round', "$yours You go down.", $data + ['taken' => $spikes, 'player_hp' => 0, 'enemy_hp' => max(0, $them->hp)]);
                break;
            }
            $back = $this->balance->rollPvpAttack($them, $me);
            $me->hp -= $back->damage;
            $aTaken += $back->damage;
            // Your thorns throw part of their blow back.
            $thorns = Balance::thorns($me, $back);
            $them->hp -= $thorns;
            $dTaken += $thorns;
            $log?->add('round', $yours.' '.self::theirSwing($back, $them->name).($thorns ? " Your thorns hit back for {$thorns}." : ''),
                $data + ['taken' => $back->damage + $spikes, 'thorns' => $thorns, 'their_result' => $back->result, 'dodged' => $back->dodged, 'player_hp' => max(0, $me->hp), 'enemy_hp' => max(0, $them->hp)]);
        }
        $outcome = $them->hp <= 0 ? 'win' : ($me->hp <= 0 ? 'loss' : 'draw');

        return ['outcome' => $outcome, 'rounds' => $round, 'attacker_taken' => $aTaken, 'defender_taken' => $dTaken];
    }

    private static function yourSwing(Hit $h, string $them): string
    {
        $crit = $h->crit ? ' critical' : '';

        return match ($h->result) {
            'miss' => 'You swing and miss.',
            'dodge' => "{$them} dodges your attack.",
            'parry' => "{$them} parries your blow.",
            'block' => "{$them} blocks your{$crit} strike, taking only {$h->damage}.",
            default => "You hit for {$h->damage}".($h->crit ? ' (critical!)' : '').'.',
        };
    }

    private static function theirSwing(Hit $h, string $them): string
    {
        $crit = $h->crit ? ' critical' : '';

        return match ($h->result) {
            'miss' => "{$them} swings and misses.",
            'dodge' => "You dodge {$them}'s attack.",
            'parry' => "You parry {$them}'s blow.",
            'block' => "You block {$them}'s{$crit} strike, taking only {$h->damage}.",
            default => "{$them} hits you for {$h->damage}".($h->crit ? ' (critical!)' : '').'.',
        };
    }

    /**
     * Each side's chance to land a swing, and to dodge, parry or block the
     * other's, as whole percentages.
     */
    private static function chances(Combatant $me, Combatant $them): array
    {
        $pct = fn (float $v) => (int) round($v * 100);
        $side = fn (Combatant $self, Combatant $other) => ['hit' => $pct(Balance::pvpHitChance($self, $other))] + array_map($pct, Balance::pvpAvoidance($other, $self));

        return ['you' => $side($me, $them), 'them' => $side($them, $me)];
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
        $revenge = $this->openRevenge($a, $d);
        $me = $this->attackerCombatant($a, (bool) $revenge);
        $counts = ['win' => 0, 'loss' => 0, 'draw' => 0];
        $rounds = 0;
        // Build the defender once; each simulated fight gets a fresh copy.
        $them = $this->defenderCombatant($d, (bool) $revenge);
        for ($i = 0; $i < self::PREVIEW_SIMULATIONS; $i++) {
            $r = $this->fight(clone $me, clone $them);
            $counts[$r['outcome']]++;
            $rounds += $r['rounds'];
        }
        $pct = fn (int $n) => (int) round($n * 100 / self::PREVIEW_SIMULATIONS);

        return [
            'attacker' => $a,
            'defender' => $d,
            'defender_fighting_def' => $this->defenderCombatant($d, (bool) $revenge)->def,
            'attacker_fighting_atk' => $me->atk,
            'odds' => ['win' => $pct($counts['win']), 'loss' => $pct($counts['loss']), 'draw' => $pct($counts['draw']), 'average_rounds' => round($rounds / self::PREVIEW_SIMULATIONS, 1), 'simulations' => self::PREVIEW_SIMULATIONS],
            'combat' => self::chances($me, $them),
            'stakes' => $this->stakes($a, $d, $me->effect('pillage_pct')),
            'energy_cost' => config('game.energy.pvp'),
            'can_attack' => $this->cannotAttack($a, $d) === null,
            'reason' => $this->cannotAttack($a, $d),
            // Attacking ends your own shield.
            'your_shield_until' => $a->isShielded() ? $a->shield_until->toIso8601String() : null,
            // They attacked you recently: this attack is revenge.
            'revenge' => $revenge ? ['until' => $revenge->revenge_until->toIso8601String(), 'atk_pct' => config('game.pvp.revenge_atk_pct')] : null,
        ];
    }

    public function attack(Character $attacker, Character $defender): array
    {
        $r = $this->characters->lockedPair($attacker->id, $defender->id, function (Character $a, Character $d) {
            $a->load('user');
            $d->load('user');
            $this->characters->regen($a);
            $this->characters->regen($d);
            if ($why = $this->cannotAttack($a, $d)) {
                throw new GameException($why);
            }

            $revenge = AttackLog::whereKey($this->openRevenge($a, $d)?->id)->lockForUpdate()->first();
            $me = $this->attackerCombatant($a, (bool) $revenge);
            $them = $this->defenderCombatant($d, (bool) $revenge);
            $stakes = $this->stakes($a, $d, $me->effect('pillage_pct'));
            $log = new BattleLog;
            $log->add('start', "You charge at {$d->name()} (level {$d->level}).", ['defender_id' => $d->id]);
            if ($revenge) {
                $revenge->update(['revenged_at' => now()]);
                $log->add('info', "Revenge! You catch {$d->name()} off guard: +".config('game.pvp.revenge_atk_pct').'% attack and no defending bonus for them.', ['revenge' => true]);
            }
            if ($a->isShielded()) {
                // Attacking gives up your own protection.
                $a->shield_until = null;
                $log->add('info', 'You lower your shield to attack. Others can attack you again.', ['shield_dropped' => true]);
            }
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
            if ($delta !== 0) {
                // Today's rating leaderboard: what each side gained or lost.
                $gain = $outcome === 'win' ? $delta : -$delta;
                app(DailyBoardService::class)->addRating($a, $gain);
                app(DailyBoardService::class)->addRating($d, -$gain);
            }
            $a->last_seen_at = now();
            $a->save();
            $d->save();

            $record = AttackLog::create([
                'attacker_id' => $a->id, 'defender_id' => $d->id, 'winner_id' => $winner?->id,
                'attacker_damage_taken' => $fight['attacker_taken'], 'defender_damage_taken' => $fight['defender_taken'],
                'silver' => $silver, 'rating_change' => $delta,
                'revenge_of_id' => $revenge?->id,
                // A window to strike back. Bots get longer, as they only act every so often.
                'revenge_until' => now()->addMinutes($d->user->is_bot ? config('game.bots.revenge_minutes') : config('game.pvp.revenge_minutes')),
            ]);

            return ['outcome' => $outcome, 'defender' => $d, 'silver' => $silver, 'rating_change' => $outcome === 'loss' ? -$delta : $delta, 'log' => $log, 'record' => $record];
        });
        // Tell the defender once the fight is saved.
        if (! $r['defender']->user->is_bot) {
            $this->notifyDefender($r['record']);
        }

        return $r;
    }

    /** A system whisper in chat, plus a live alert (and a Discord DM via the bot). */
    private function notifyDefender(AttackLog $l): void
    {
        $l->load('attacker.user', 'defender.user');
        $p = PlayerAttacked::payload($l);
        $what = $p['was_revenge'] ? 'took revenge on you' : 'attacked you';
        $result = match ($p['outcome']) {
            'won' => 'You beat them off and took '.number_format($p['silver']).' silver (+'.$p['rating_change'].' rating).',
            'lost' => 'They won and took '.number_format($p['silver']).' silver ('.$p['rating_change'].' rating).',
            default => 'Neither of you landed the final blow.',
        };
        $revenge = $p['revenge_until'] ? ' Counter-attack within '.config('game.pvp.revenge_minutes').' minutes for revenge: +'.config('game.pvp.revenge_atk_pct').'% attack and no defending bonus for them.' : '';
        $this->chat->notify($l->defender->user, "⚔ {$p['attacker']} {$what}. {$result}{$revenge}", [Mention::player($l->attacker)]);
        event(new PlayerAttacked($l));
    }
}
