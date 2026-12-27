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
use App\Models\PendingAttack;
use App\Events\AttackIncoming;
use App\Events\AttackSettled;

/** Blood Ranks: player-versus-player attacks. */
class PvpService
{
    /** Fights simulated to estimate the odds shown before attacking. */
    public const PREVIEW_SIMULATIONS = 200;

    public function __construct(
        private readonly Balance $balance,
        private readonly CharacterService $characters,
        private readonly ChatService $chat,
        private readonly GuildService $guilds,
        private readonly ExchangeService $exchange,
    ) {}

    /**
     * Ids of everyone in an attack still waiting on its counter window, for
     * checking a whole list of players with one query.
     *
     * @return array<int, true>
     */
    public function busyIds(): array
    {
        $open = PendingAttack::open()->get(['attacker_id', 'defender_id']);

        return $open->pluck('attacker_id')->merge($open->pluck('defender_id'))->flip()->map(fn () => true)->all();
    }

    private function busy(Character $c, ?array $busyIds): bool
    {
        return $busyIds !== null ? isset($busyIds[$c->id])
            : PendingAttack::open()->where(fn ($q) => $q->where('attacker_id', $c->id)->orWhere('defender_id', $c->id))->exists();
    }

    /**
     * Why $a cannot attack $d right now, or null. Pass $busyIds (from
     * busyIds) when checking many players to skip queries per player.
     *
     * @param  array<int, true>|null  $busyIds
     */
    public function cannotAttack(Character $a, Character $d, ?array $busyIds = null): ?string
    {
        if ($a->id === $d->id) {
            return 'You cannot attack yourself.';
        }
        if ($why = $a->expeditionBlock('attack other players')) {
            return $why;
        }
        if ($d->onExpedition()) {
            return "{$d->name()} is away on an expedition and cannot be attacked.";
        }
        if ($d->user?->isExchangeBroker()) {
            return "{$d->name()} is an exchange merchant and cannot be attacked.";
        }
        if ($a->guild_id && $a->guild_id === $d->guild_id) {
            return "{$d->name()} is in your guild.";
        }
        if ($d->isShielded()) {
            return "{$d->name()} is shielded and cannot be attacked right now.";
        }
        $range = (int) config('game.pvp.level_range');
        // Guilds at war can reach each other's members across a wider range.
        if (abs($d->level - $a->level) > $range && GuildService::atWar($a, $d)) {
            $range = max($range, (int) config('game.guild.war.level_range'));
        }
        if (abs($d->level - $a->level) > $range) {
            return "You can only attack players within {$range} levels of you (level ".max(1, $a->level - $range).'–'.($a->level + $range).').';
        }
        if ($this->busy($a, $busyIds)) {
            return 'You are already in a fight. Wait a few seconds for it to finish.';
        }
        if ($this->busy($d, $busyIds)) {
            return "{$d->name()} is in the middle of a fight. Try again in a few seconds.";
        }
        if ($a->energy < config('game.energy.pvp')) {
            return 'You need '.config('game.energy.pvp').' energy to attack another player.';
        }
        if ($a->hp < ceil($a->effectiveMaxHp() * config('game.pvp.min_hp_pct') / 100)) {
            return 'You need at least '.config('game.pvp.min_hp_pct').'% health to attack.';
        }

        return null;
    }

    /** Can $d counter an attack by $a? Only someone the attacker's level or lower. */
    public function canCounter(Character $a, Character $d): bool
    {
        return $d->level <= $a->level;
    }

    /**
     * The defender as they fight: dug in, with their defence bonus applied, and
     * never at 0 HP. An attacker caught by a counter fights without it.
     */
    private function defenderCombatant(Character $d, bool $countered = false): Combatant
    {
        $them = $d->combatant();
        $bonus = $countered ? 1.0 : config('game.pvp.defender_def_bonus');
        $them = $them->withDef((int) round($them->def * ($bonus + $them->effect('pvp_def_pct') / 100)));
        $them->hp = max(1, $them->hp);

        return $them;
    }

    /** The one striking; a counterattack lends extra attack (and never starts at 0 HP). */
    private function attackerCombatant(Character $a, bool $counter = false): Combatant
    {
        $me = $a->combatant();
        if (! $counter) {
            return $me;
        }
        $me = $me->withAtk((int) round($me->atk * (1 + config('game.pvp.counter_atk_pct') / 100)));
        $me->hp = max(1, $me->hp);

        return $me;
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

    /** Silver (wallet + open gold buy-order escrow) and rating at stake either way. */
    private function stakes(Character $a, Character $d, int $pillagePct): array
    {
        $dSilver = $d->silver + ExchangeService::buyEscrow($d);
        $aSilver = $a->silver + ExchangeService::buyEscrow($a);

        return [
            'win' => ['silver' => (int) round($dSilver * (config('game.pvp.pillage_pct') + $pillagePct / 100)), 'rating' => Balance::ratingDelta($a->rating, $d->rating)],
            'loss' => ['silver' => -(int) round($aSilver * config('game.pvp.pillage_pct')), 'rating' => -Balance::ratingDelta($d->rating, $a->rating)],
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
        $me = $this->attackerCombatant($a);
        $counts = ['win' => 0, 'loss' => 0, 'draw' => 0];
        $rounds = 0;
        // Build the defender once; each simulated fight gets a fresh copy.
        $them = $this->defenderCombatant($d);
        for ($i = 0; $i < self::PREVIEW_SIMULATIONS; $i++) {
            $r = $this->fight(clone $me, clone $them);
            $counts[$r['outcome']]++;
            $rounds += $r['rounds'];
        }
        $pct = fn (int $n) => (int) round($n * 100 / self::PREVIEW_SIMULATIONS);

        return [
            'attacker' => $a,
            'defender' => $d,
            'defender_fighting_def' => $them->def,
            'attacker_fighting_atk' => $me->atk,
            'odds' => ['win' => $pct($counts['win']), 'loss' => $pct($counts['loss']), 'draw' => $pct($counts['draw']), 'average_rounds' => round($rounds / self::PREVIEW_SIMULATIONS, 1), 'simulations' => self::PREVIEW_SIMULATIONS],
            'combat' => self::chances($me, $them),
            'stakes' => $this->stakes($a, $d, $me->effect('pillage_pct')),
            'energy_cost' => config('game.energy.pvp'),
            'can_attack' => $this->cannotAttack($a, $d) === null,
            'reason' => $this->cannotAttack($a, $d),
            // Attacking ends your own shield.
            'your_shield_until' => $a->isShielded() ? $a->shield_until->toIso8601String() : null,
            // They'll get a few seconds to counter: then the fight is theirs.
            'counter' => $this->canCounter($a, $d) && ! $d->user->is_bot ? ['seconds' => (int) config('game.pvp.counter_seconds'), 'atk_pct' => (int) config('game.pvp.counter_atk_pct')] : null,
        ];
    }

    /**
     * Attack another player. If they can counter (they're your level or
     * lower), the fight waits counter_seconds for them and this returns
     * ['pending' => ...]; otherwise (or against a bot) it is settled now and
     * this returns the result as you saw it.
     */
    public function attack(Character $attacker, Character $defender): array
    {
        $pending = $this->characters->lockedPair($attacker->id, $defender->id, function (Character $a, Character $d) {
            $a->load('user');
            $d->load('user');
            $this->characters->regen($a);
            $this->characters->regen($d);
            if ($why = $this->cannotAttack($a, $d)) {
                throw new GameException($why);
            }
            $a->energy -= config('game.energy.pvp');
            $dropped = $a->isShielded();
            if ($dropped) {
                $a->shield_until = null; // attacking gives up your own protection
            }
            $a->last_seen_at = now();
            $a->save();
            // Players who can counter get a few seconds to; bots decide on the spot.
            $wait = $this->canCounter($a, $d) && ! $d->user->is_bot;

            return PendingAttack::create([
                'attacker_id' => $a->id, 'defender_id' => $d->id, 'shield_dropped' => $dropped,
                'resolves_at' => $wait ? now()->addSeconds(config('game.pvp.counter_seconds')) : now(),
            ]);
        });
        if ($pending->resolves_at->isFuture()) {
            event(new AttackIncoming($pending));

            return ['pending' => $this->pendingPayload($pending)];
        }

        return $this->resolve($pending);
    }

    /** An attack still in its counter window, for either side. */
    public function pendingPayload(PendingAttack $p): array
    {
        $p->loadMissing('attacker.user', 'defender.user');

        return [
            'id' => $p->id,
            'attacker' => $p->attacker->name(),
            'attacker_level' => $p->attacker->level,
            'defender' => $p->defender->name(),
            'resolves_at' => $p->resolves_at->toIso8601String(),
            'seconds' => max(0, (int) ceil(now()->diffInMilliseconds($p->resolves_at, false) / 1000)),
            'counter_atk_pct' => (int) config('game.pvp.counter_atk_pct'),
        ];
    }

    /**
     * Settles an attack whose window has closed, as a normal attack (or a
     * bot's counter). Returns the result as the attacker saw it, or
     * ['pending' => ...] if the window is still open. Safe to call again.
     */
    public function resolve(PendingAttack $pending): array
    {
        return $this->settleOnce($pending, false) ?? ['pending' => $this->pendingPayload($pending)];
    }

    /** The defender counters within the window: the fight is fought as theirs. Returns it as they saw it. */
    public function counter(Character $me, PendingAttack $pending): array
    {
        if ($pending->defender_id !== $me->id) {
            throw new GameException('That attack is not on you.');
        }
        if ($why = $me->fresh()->expeditionBlock('fight back')) {
            throw new GameException($why);
        }
        $r = $this->settleOnce($pending, true);
        if (! $r || ! isset($r['counter_view'])) {
            throw new GameException('Too late: that fight is already over.');
        }

        return $r['counter_view'];
    }

    /** Settles every attack whose window has closed (the scheduler's sweep). */
    public function resolveDue(): int
    {
        $due = PendingAttack::open()->where('resolves_at', '<=', now())->orderBy('id')->limit(100)->get();
        foreach ($due as $p) {
            try {
                $this->resolve($p);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $due->count();
    }

    /**
     * Settles the attack once, under locks. $counter: the defender pressed
     * Counter (only accepted inside the window). Returns null when it can't
     * be settled yet (window still open), and on a counter attempt that
     * came too late returns the stored result without a counter_view.
     */
    private function settleOnce(PendingAttack $pending, bool $counter): ?array
    {
        $r = $this->characters->lockedPair($pending->attacker_id, $pending->defender_id, function (Character $a, Character $d) use ($pending, $counter) {
            $p = PendingAttack::whereKey($pending->id)->lockForUpdate()->firstOrFail();
            if ($p->resolved_at) {
                return ['stored' => $p->result];
            }
            $open = $p->resolves_at->isFuture();
            if ($counter && ! $open && $p->resolves_at->diffInMilliseconds(now()) > 1500) {
                $counter = false; // a moment's grace for the click in flight, no more
            }
            if (! $counter && $open) {
                return null;
            }
            $a->load('user');
            $d->load('user');
            $this->characters->regen($a);
            $this->characters->regen($d);
            // A bot that can counter sometimes does.
            if (! $counter && $d->user->is_bot && $this->canCounter($a, $d) && random_int(1, 100) <= config('game.bots.counter_pct')) {
                $counter = true;
            }

            $log = new BattleLog;
            if ($counter) {
                $striker = $d;
                $target = $a;
                $log->add('start', "{$a->name()} attacks, and you counter! +".config('game.pvp.counter_atk_pct')."% attack, and no defending bonus for them.", ['defender_id' => $a->id, 'counter' => true]);
            } else {
                $striker = $a;
                $target = $d;
                $log->add('start', "You charge at {$d->name()} (level {$d->level}).", ['defender_id' => $d->id]);
                if ($p->shield_dropped) {
                    $log->add('info', 'You lower your shield to attack. Others can attack you again.', ['shield_dropped' => true]);
                }
            }
            $s = $this->settle($striker, $target, $counter, $log);
            $this->guilds->recordFight($a->guild_id, $d->guild_id, $s['winner']?->guild_id);

            $record = AttackLog::create([
                'attacker_id' => $a->id, 'defender_id' => $d->id, 'winner_id' => $s['winner']?->id,
                'attacker_damage_taken' => $counter ? $s['target_taken'] : $s['striker_taken'],
                'defender_damage_taken' => $counter ? $s['striker_taken'] : $s['target_taken'],
                'silver' => $s['silver'], 'rating_change' => $s['delta'], 'countered' => $counter,
            ]);
            // What the attacker sees: their own log, or, when countered, the gist of it.
            $aWon = $s['winner']?->id === $a->id;
            $sign = $s['winner'] === null ? 0 : ($aWon ? 1 : -1);
            $attackerLog = $log;
            if ($counter) {
                $attackerLog = new BattleLog;
                $attackerLog->add('start', "You charge at {$d->name()} (level {$d->level}).", ['defender_id' => $d->id]);
                $attackerLog->add('info', "{$d->name()} counters! They hit harder and you lose your defending bonus.", ['countered' => true]);
                $attackerLog->add($sign > 0 ? 'win' : ($sign < 0 ? 'loss' : 'draw'), match ($sign) {
                    1 => "You beat off their counter and took ".number_format($s['silver'])." silver. +{$s['delta']} rating.",
                    -1 => "Their counter beat you. They took ".number_format($s['silver'])." silver. -{$s['delta']} rating. You're shielded for an hour.",
                    default => 'Neither of you could land the final blow. A draw.',
                }, ['silver' => $sign * $s['silver'], 'rating' => $sign * $s['delta']]);
            }
            $view = fn (int $sign, BattleLog $l, Character $foe) => [
                'outcome' => ['-1' => 'loss', '0' => 'draw', '1' => 'win'][(string) $sign],
                'defender' => ['name' => $foe->name(), 'level' => $foe->level],
                'silver' => $sign * $s['silver'], 'rating_change' => $sign * $s['delta'],
                'countered' => $counter, 'log' => $l->events(),
            ];
            $result = $view($sign, $attackerLog, $d);
            $p->update(['resolved_at' => now(), 'countered_at' => $counter ? now() : null, 'attack_log_id' => $record->id, 'result' => $result]);

            return ['stored' => $result, 'record' => $record, 'counter_view' => $counter ? $view(-$sign, $log, $a) : null, 'defender_is_bot' => $d->user->is_bot];
        });
        if ($r === null) {
            return null;
        }
        if (isset($r['record'])) {
            // Tell both sides once it's saved: the defender how it went, the attacker's screen to stop waiting.
            if (! $r['defender_is_bot']) {
                $this->notifyDefender($r['record']);
            }
            event(new AttackSettled($pending->fresh()));
        }

        return array_filter(['counter_view' => $r['counter_view'] ?? null]) + $r['stored'];
    }

    /**
     * The fight itself, $striker against $target, and what changes hands.
     * Mutates and saves both characters.
     *
     * @return array{winner: ?Character, silver: int, delta: int, striker_taken: int, target_taken: int}
     */
    private function settle(Character $striker, Character $target, bool $counter, BattleLog $log): array
    {
        $me = $this->attackerCombatant($striker, $counter);
        $them = $this->defenderCombatant($target, $counter);
        $stakes = $this->stakes($striker, $target, $me->effect('pillage_pct'));
        $fight = $this->fight($me, $them, $log);
        $striker->hp = max(0, $me->hp);
        $target->hp = max(0, $them->hp);
        $silver = $delta = 0;
        $winner = null;

        if ($fight['outcome'] === 'win') {
            $winner = $striker;
            $silver = $this->takeSilver($target, $stakes['win']['silver']);
            $delta = $stakes['win']['rating'];
            $tax = $this->guilds->tax($striker, $silver);
            $striker->silver += $silver - $tax;
            $striker->rating += $delta;
            $target->rating -= $delta;
            $target->shield_until = now()->addSeconds(config('game.pvp.shield_seconds'));
            $log->add('win', "Victory! You overpowered {$target->name()} and took ".number_format($silver).' silver'.self::taxNote($tax).". +$delta rating. {$target->name()} is shielded for an hour.", ['silver' => $silver, 'rating' => $delta, 'guild_tax' => $tax]);
        } elseif ($fight['outcome'] === 'loss') {
            $winner = $target;
            $silver = $this->takeSilver($striker, -$stakes['loss']['silver']);
            $delta = -$stakes['loss']['rating'];
            $target->silver += $silver - $this->guilds->tax($target, $silver);
            $striker->rating -= $delta;
            $target->rating += $delta;
            $log->add('loss', "Defeat. {$target->name()} beat you back and took ".number_format($silver)." silver. -$delta rating.", ['silver' => -$silver, 'rating' => -$delta]);
        } else {
            $log->add('draw', 'Neither of you could land the final blow. A draw.');
        }
        if ($delta !== 0) {
            // Today's rating leaderboard: what each side gained or lost.
            $gain = $winner === $striker ? $delta : -$delta;
            app(DailyBoardService::class)->addRating($striker, $gain);
            app(DailyBoardService::class)->addRating($target, -$gain);
        }
        $striker->save();
        $target->save();

        return ['winner' => $winner, 'silver' => $silver, 'delta' => $delta, 'striker_taken' => $fight['attacker_taken'], 'target_taken' => $fight['defender_taken']];
    }

    /**
     * Takes up to $amount silver from $loser, cancelling open gold buy orders
     * (lowest-priced first) inside the active transaction if wallet silver is
     * short. Returns the actual silver taken so winner never receives phantom silver.
     */
    private function takeSilver(Character $loser, int $amount): int
    {
        if ($amount <= 0) {
            return 0;
        }
        if ($loser->silver < $amount) {
            $loser->silver += $this->exchange->liquidateBuyEscrow($loser, $amount - (int) $loser->silver);
        }
        $taken = min((int) $loser->silver, $amount);
        $loser->silver -= $taken;

        return $taken;
    }

    private static function taxNote(int $tax): string
    {
        return $tax > 0 ? ' ('.number_format($tax).' to your guild bank)' : '';
    }

    /** A system whisper in chat, plus a live alert (and a Discord DM via the bot). */
    private function notifyDefender(AttackLog $l): void
    {
        $l->load('attacker.user', 'defender.user');
        $p = PlayerAttacked::payload($l);
        $what = $p['countered'] ? 'attacked you and you countered' : 'attacked you';
        $result = match ($p['outcome']) {
            'won' => 'You won and took '.number_format($p['silver']).' silver (+'.$p['rating_change'].' rating).',
            'lost' => 'They won and took '.number_format($p['silver']).' silver ('.$p['rating_change'].' rating).',
            default => 'Neither of you landed the final blow.',
        };
        $this->chat->notify($l->defender->user, "⚔ {$p['attacker']} {$what}. {$result}", [Mention::player($l->attacker)]);
        event(new PlayerAttacked($l));
    }
}
