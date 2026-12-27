<?php

namespace App\Services\Game;

use App\Enums\Rarity;
use App\Enums\Slot;
use App\Events\PlayerNotice;
use App\Game\Balance;
use App\Game\BattleLog;
use App\Game\Combatant;
use App\Game\GameException;
use App\Game\Mention;
use App\Http\Resources\ItemResource;
use App\Models\Character;
use App\Models\Encounter;
use App\Models\EncounterFighter;
use App\Models\EncounterStrike;
use App\Models\Enemy;
use App\Models\Item;
use App\Models\LootDrop;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\RateLimiter;

class HuntService
{
    public function __construct(
        private readonly Balance $balance,
        private readonly CharacterService $characters,
        private readonly InventoryService $inventory,
        private readonly ChatService $chat,
        private readonly PartyService $parties,
        private readonly PetService $pets,
        private readonly GuildService $guilds,
    ) {}

    public function energyCost(array $effects, bool $won): int
    {
        $base = config($won ? 'game.energy.hunt_win' : 'game.energy.hunt_loss');

        return max(1, $base - (int) ($effects['hunt_energy'] ?? 0));
    }

    /** @return array{fight:int, win:int, loss:int, flee:int} what hunting costs $c in energy */
    public function energyCosts(Character $c): array
    {
        $fx = $c->effects();

        return ['fight' => max($this->energyCost($fx, true), $this->energyCost($fx, false)), 'win' => $this->energyCost($fx, true), 'loss' => $this->energyCost($fx, false), 'flee' => config('game.energy.search')];
    }

    /** Fights simulated to estimate the odds shown before a hunt. */
    public const SIMULATIONS = 200;

    /**
     * Picks an enemy for a hunt. The rarity roll caps how rare it can be:
     * anything near your level up to that rarity may turn up. Given a
     * character, it also makes sure they could win from full health: if the
     * find would be hopeless (players who level faster than their gear and
     * training), a weaker creature they can beat turns up instead.
     */
    public function selectEnemy(Character|int $who): Enemy
    {
        $level = $who instanceof Character ? $who->level : $who;
        [$lo, $hi] = Balance::huntLevelWindow($level);
        $rarity = $this->balance->rollHuntRarity();
        $pick = Enemy::where('is_boss', false)->whereBetween('level', [$lo, $hi])->where('rarity', '<=', $rarity)->inRandomOrder()->first()
            ?? Enemy::where('is_boss', false)->orderByRaw('ABS(CAST(level AS SIGNED) - ?)', [$level])->orderBy('rarity')->firstOrFail(); // level is unsigned: cast so level - $level can go below 0
        if (! $who instanceof Character) {
            return $pick;
        }

        $me = $who->huntCombatant();
        $me = new Combatant($me->name, $me->level, $me->atk, $me->def, $me->maxHp, $me->maxHp, $me->effects);
        $floor = config('game.hunt.min_win_pct');
        if ($this->winPct($me, $pick) >= $floor) {
            return $pick;
        }

        // Find the highest level of common creature they can still beat (win odds fall as level rises).
        $levels = Enemy::where('is_boss', false)->where('rarity', 1)->where('level', '<=', $pick->level)->distinct()->orderBy('level')->pluck('level')->all();
        $best = 0;
        for ($a = 0, $b = count($levels) - 1; $a <= $b;) {
            $mid = intdiv($a + $b, 2);
            $toughest = Enemy::where('is_boss', false)->where('rarity', 1)->where('level', $levels[$mid])->orderByDesc('hp')->orderByDesc('atk')->first();
            if ($this->winPct($me, $toughest) >= $floor) {
                $best = $mid;
                $a = $mid + 1;
            } else {
                $b = $mid - 1;
            }
        }
        $top = $levels[$best] ?? 1;

        return Enemy::where('is_boss', false)->where('rarity', 1)->whereBetween('level', [max(1, $top - 2), $top])->inRandomOrder()->first() ?? $pick;
    }

    /** Rough chance (%) that $me wins against $enemy, by quick simulation. */
    private function winPct(Combatant $me, Enemy $enemy): int
    {
        $n = config('game.hunt.check_fights');
        $wins = 0;
        for ($i = 0; $i < $n; $i++) {
            $wins += $this->battle(clone $me, $enemy->combatant(), $enemy->name)['outcome'] === 'win' ? 1 : 0;
        }

        return (int) round($wins * 100 / $n);
    }

    /** Why $c cannot start a fight right now, or null. */
    private function cannotFight(Character $c): ?string
    {
        if ($why = $c->expeditionBlock('hunt')) {
            return $why;
        }
        if ($c->hp <= 0) {
            return 'You are unconscious. Wait for your health to recover or drink a potion.';
        }
        if ($c->energy < $this->energyCost($c->combatant()->effects, true)) {
            return 'You are too tired to fight. Rest a while or drink an energy potion.';
        }

        return null;
    }

    /** The fight $c is in right now, if it is still going. */
    public function active(Character $c): ?Encounter
    {
        $e = $c->encounter_id ? Encounter::find($c->encounter_id) : null;

        return $e?->isLive() ? $e : null;
    }

    private function minutes(): Carbon
    {
        return now()->addMinutes(config('game.encounters.minutes'));
    }

    /**
     * Searches the wilds. Finding something is free; you then choose to fight
     * it or flee. Searching again shows the same enemy (or the fight you
     * joined) until it is over.
     */
    public function search(Character $character): array
    {
        return $this->characters->locked($character, function (Character $c) {
            $this->characters->regen($c);
            $e = $this->active($c);
            $this->seen($c);
            if (! $e) {
                if ($why = $this->cannotFight($c)) {
                    throw new GameException($why);
                }
                $enemy = $this->selectEnemy($c);
                $e = Encounter::create(['enemy_id' => $enemy->id, 'finder_id' => $c->id, 'hp' => $enemy->hp, 'max_hp' => $enemy->hp, 'expires_at' => $this->minutes()]);
                $e->fighters()->create(['character_id' => $c->id]);
                $c->encounter_id = $e->id;
                $c->save();
            }

            return $this->view($c, $e);
        });
    }

    /**
     * A fight you were in that someone else finished, and what you got from
     * it, until you've moved on (searched or joined another) or half an hour
     * has passed. However your screen missed it, it can show the result.
     *
     * @return array{id:int, enemy:Enemy, by:?string, shared:bool, rewards:?array}|null
     */
    public function endedFor(Character $c): ?array
    {
        $f = EncounterFighter::with('encounter.enemy', 'encounter.killer.user')->where('character_id', $c->id)
            ->whereNotNull('result')->whereNull('seen_at')->where('updated_at', '>', now()->subMinutes(30))
            ->latest('updated_at')->latest('id')->first();
        if (! $f || ! $f->encounter) {
            return null;
        }
        $rewards = $f->result['rewards'] ?? null;
        if ($rewards) {
            $names = Item::whereIn('id', array_keys($rewards['items'] ?? []))->pluck('name', 'id');
            $rewards['item_names'] = collect($rewards['items'] ?? [])->map(fn ($n, $id) => ($names[$id] ?? '?').($n > 1 ? " ×$n" : ''))->values()->all();
            $rewards['loot'] = ItemResource::collection(Item::whereIn('id', array_keys($rewards['items'] ?? []))->get())->resolve();
        }

        return ['id' => $f->encounter_id, 'enemy' => $f->encounter->enemy, 'by' => $f->encounter->killer?->name(), 'shared' => (bool) $rewards, 'rewards' => $rewards, 'feed' => EncounterStrike::feed($f->encounter)];
    }

    /** Moving on: the results of fights others finished have been seen. */
    private function seen(Character $c): void
    {
        EncounterFighter::where('character_id', $c->id)->whereNotNull('result')->whereNull('seen_at')->update(['seen_at' => now()]);
    }

    /** Records what a fighter got when someone else finished the fight. */
    private function record(Encounter $e, int $characterId, ?array $rewards): void
    {
        EncounterFighter::where('encounter_id', $e->id)->where('character_id', $characterId)->whereNull('left_at')
            ->update(['result' => json_encode(['rewards' => $rewards]), 'seen_at' => null]);
    }

    /** The fight you are in with your odds, or null. */
    public function current(Character $character): ?array
    {
        $c = $this->characters->refresh($character);
        $e = $this->active($c);

        return $e ? $this->view($c, $e) : null;
    }

    /** A fight as $c sees it: the enemy's health, who is fighting, and $c's odds. */
    public function view(Character $c, Encounter $e): array
    {
        $enemy = $e->enemy;
        $boon = $c->partyBoon();
        $me = $c->huntCombatant($boon);
        // Everyone else standing in the fight strikes with you, so they count toward your odds.
        $allies = array_column($this->allies($e, $c), 'combatant');
        $counts = ['win' => 0, 'loss' => 0, 'draw' => 0];
        $rounds = 0;
        for ($i = 0; $i < self::SIMULATIONS; $i++) {
            $r = $this->battle(clone $me, $enemy->combatant($e->hp), $enemy->name, null, array_map(fn (Combatant $a) => clone $a, $allies));
            $counts[$r['outcome']]++;
            $rounds += $r['rounds'];
        }
        $pct = fn (int $n) => (int) round($n * 100 / self::SIMULATIONS);
        $fighters = $this->fighters($e, $c);
        $inIt = $fighters->contains('is_you', true);

        return [
            'id' => $e->id,
            'enemy' => $enemy,
            'hp' => (int) $e->hp,
            'max_hp' => (int) $e->max_hp,
            'fighters' => $fighters,
            'feed' => EncounterStrike::feed($e),
            'is_public' => $e->is_public,
            'expires_at' => $e->expires_at->toIso8601String(),
            'can_call_help' => $inIt && ! $e->is_public,
            'party_boon' => array_sum($boon) > 0 ? $boon : null,
            'odds' => ['win' => $pct($counts['win']), 'loss' => $pct($counts['loss']), 'draw' => $pct($counts['draw']), 'average_rounds' => round($rounds / self::SIMULATIONS, 1), 'simulations' => self::SIMULATIONS],
            'energy' => ['win' => $this->energyCost($me->effects, true), 'loss' => $this->energyCost($me->effects, false), 'draw' => config('game.energy.search'), 'flee' => config('game.energy.search')],
            'can_fight' => $inIt && $this->cannotFight($c) === null,
            'reason' => $inIt ? $this->cannotFight($c) : 'Join the fight first.',
        ];
    }

    private function fighters(Encounter $e, ?Character $viewer = null): Collection
    {
        return $e->present()->with('character.user', 'character.equipped.item')->orderBy('id')->get()->map(fn (EncounterFighter $f) => [
            'name' => $f->character->name(),
            'level' => $f->character->level,
            'hp' => $f->character->hp,
            'max_hp' => $f->character->effectiveMaxHp(),
            'damage' => (int) $f->damage,
            'is_finder' => $f->character_id === $e->finder_id,
            'is_you' => $f->character_id === $viewer?->id,
        ])->values();
    }

    /** A short summary of a fight for lists and live updates. */
    public function summary(Encounter $e): array
    {
        $e->loadMissing('enemy', 'finder.user');

        return [
            'id' => $e->id,
            'enemy' => ['id' => $e->enemy->id, 'name' => $e->enemy->name, 'level' => $e->enemy->level, 'rarity' => $e->enemy->rarity, 'rarity_name' => Rarity::from($e->enemy->rarity)->label()],
            'hp' => (int) $e->hp,
            'max_hp' => (int) $e->max_hp,
            'finder' => $e->finder?->name(),
            'fighters' => $e->present()->with('character.user')->get()->map(fn (EncounterFighter $f) => $f->character->name())->values(),
            'is_public' => $e->is_public,
            'status' => $e->status,
            'expires_at' => $e->expires_at->toIso8601String(),
        ];
    }

    /** Fights $c can join: ones a party-mate is in, and calls for help. */
    public function joinable(Character $c): array
    {
        $c->refresh();
        $mates = $c->party_id ? Character::where('party_id', $c->party_id)->where('id', '<>', $c->id)->pluck('id') : collect();

        return Encounter::live()->with('enemy', 'finder.user')->withCount('present')
            ->where(fn ($q) => $q->where('is_public', true)->orWhereHas('present', fn ($f) => $f->whereIn('character_id', $mates)))
            ->whereDoesntHave('present', fn ($f) => $f->where('character_id', $c->id))
            ->latest('id')->limit(20)->get()
            ->filter(fn (Encounter $e) => $e->present_count < config('game.encounters.max_fighters'))
            ->map(fn (Encounter $e) => $this->summary($e) + ['party' => $mates->contains($e->finder_id) || $e->present()->whereIn('character_id', $mates)->exists()])
            ->values()->all();
    }

    /** Joins someone else's fight. */
    public function join(Character $character, int $encounterId): array
    {
        $r = $this->characters->locked($character, function (Character $c) use ($encounterId) {
            $this->characters->regen($c);
            if ($this->active($c)?->id === $encounterId) {
                return [$c, Encounter::find($encounterId), false];
            }
            if ($this->active($c)) {
                throw new GameException('You are already in a fight. Finish it or flee first.');
            }
            if ($why = $c->expeditionBlock('join fights')) {
                throw new GameException($why);
            }
            $e = Encounter::lockForUpdate()->find($encounterId);
            if (! $e || ! $e->isLive()) {
                throw new GameException('That fight is over.');
            }
            $this->seen($c);
            $mates = $c->party_id ? Character::where('party_id', $c->party_id)->pluck('id') : collect();
            if (! $e->is_public && ! $e->present()->whereIn('character_id', $mates)->exists()) {
                throw new GameException('You can join fights your party is in, or ones someone has called for help with.');
            }
            if ($e->present()->count() >= config('game.encounters.max_fighters')) {
                throw new GameException('That fight is full.');
            }
            $f = $e->fighters()->firstOrNew(['character_id' => $c->id]);
            $f->left_at = null;
            $f->save();
            $e->update(['expires_at' => $this->minutes()]);
            $c->encounter_id = $e->id;
            $c->last_seen_at = now();
            $c->save();

            return [$c, $e, true];
        });
        [$c, $e, $joined] = $r;
        if ($joined) {
            $this->tellFighters($e, $c, 'joined');
            if ($e->finder_id !== $c->id && ($finder = $e->finder()->with('user')->first()) && $e->present()->where('character_id', $finder->id)->exists()) {
                $this->chat->notify($finder->user, "{$c->name()} joined your fight against the {$e->enemy->name}!", [Mention::player($c), Mention::enemy($e->enemy)]);
            }
        }

        return $this->view($c->fresh(), $e->fresh());
    }

    /**
     * Opens your fight to everyone and announces it in world chat. Party
     * members can always join; this brings in anyone else.
     */
    public function callForHelp(Character $character): Encounter
    {
        $key = 'hunt-help:'.$character->id;
        if (RateLimiter::tooManyAttempts($key, 1)) {
            throw new GameException('You called for help a moment ago. Give them a minute to arrive.');
        }
        $e = $this->characters->locked($character, function (Character $c) {
            $e = $this->active($c) ?? throw new GameException('You are not facing anything. Search the wilds first.');
            if ($e->is_public) {
                throw new GameException('You have already called for help with this fight.');
            }
            $e->update(['is_public' => true, 'expires_at' => $this->minutes()]);

            return $e;
        });
        RateLimiter::hit($key, 120);
        $enemy = $e->enemy;
        $rarity = Rarity::from($enemy->rarity)->label();
        $left = (int) floor($e->hp * 100 / max(1, $e->max_hp));
        $user = $character->user()->first();
        $this->chat->system("📯 {$user->name} calls for help against ".CrateService::article($rarity)." {$rarity} {$enemy->name} (level {$enemy->level}, {$left}% health left)! Join from the Hunt page.", links: [Mention::player($user), Mention::enemy($enemy)]);
        $this->tellFighters($e, $character, 'help');

        return $e;
    }

    /** Leaves the fight, for a little energy. The enemy stays for anyone still in it. */
    public function flee(Character $character): Enemy
    {
        $e = $this->characters->locked($character, function (Character $c) {
            $this->characters->regen($c);
            $e = $this->active($c) ?? throw new GameException('You are not facing anything. Search the wilds first.');
            $cost = config('game.energy.search');
            if ($c->energy < $cost) {
                throw new GameException("You need $cost energy to slip away. Rest a while or drink an energy potion.");
            }
            $c->energy -= $cost;
            $this->leave($c, $e);

            return $e;
        });
        $this->tellFighters($e, $character, 'left');

        return $e->enemy;
    }

    /** Takes $c out of $e (inside their lock); the last one out ends it. */
    private function leave(Character $c, Encounter $e): void
    {
        $e->fighters()->where('character_id', $c->id)->update(['left_at' => now()]);
        if (! $e->present()->exists()) {
            $e->update(['status' => 'gone']);
        }
        $c->encounter_id = null;
        $c->last_seen_at = now();
        $c->save();
    }

    /** Lets everyone else in the fight know something happened. */
    private function tellFighters(Encounter $e, Character $by, string $what, array $extra = []): void
    {
        $summary = $this->summary($e->fresh());
        $ids = $e->present()->where('character_id', '<>', $by->id)->pluck('character_id');
        foreach (Character::with('user')->whereIn('id', $ids)->get() as $f) {
            event(new PlayerNotice($f->user, 'encounter', ['event' => $what, 'by' => $by->name(), 'encounter' => $summary] + $extra));
        }
    }

    /**
     * One fight (mutates every combatant's hp). The same rules run for real
     * hunts and for the odds simulations. Allies (others in the encounter who
     * are still standing) strike alongside you each round; the creature hits
     * back at one of you. It ends when the creature falls, you fall, or the
     * rounds run out.
     *
     * @param  Combatant[]  $allies
     * @return array{outcome:string, rounds:int, dealt:int[]} dealt: damage by you (0) and each ally (1..)
     */
    private function battle(Combatant $me, Combatant $foe, string $name, ?BattleLog $log = null, array $allies = []): array
    {
        $round = 0;
        $team = array_merge([$me], array_values($allies));
        $dealt = array_fill(0, count($team), 0);
        while ($me->hp > 0 && $foe->hp > 0 && $round < config('game.max_rounds')) {
            $round++;
            $line = [];
            $data = ['round' => $round];
            foreach ($team as $i => $f) {
                if ($f->hp <= 0) {
                    continue;
                }
                $hit = $this->balance->rollHuntDamage($f, $foe);
                $dealt[$i] += min($hit->damage, max(0, $foe->hp)); // overkill doesn't count toward your share
                $foe->hp -= $hit->damage;
                $healed = 0;
                if (($steal = $f->effect('lifesteal_pct')) > 0 && $hit->damage > 0) {
                    $healed = (int) ceil($hit->damage * $steal / 100);
                    $f->hp = min($f->maxHp, $f->hp + $healed);
                }
                $who = $i === 0 ? 'You hit' : "{$f->name} hits";
                $line[] = "$who for {$hit->damage}".($hit->crit ? ' (critical!)' : '').'.';
                if ($i === 0) {
                    $data += ['damage' => $hit->damage, 'crit' => $hit->crit, 'healed' => $healed];
                } else {
                    $data['allies'][] = ['name' => $f->name, 'damage' => $hit->damage, 'crit' => $hit->crit];
                }
                if ($foe->hp <= 0) {
                    break;
                }
            }
            if ($foe->hp <= 0) {
                $log?->add('player_hit', implode(' ', $line)." The {$name} falls.", $data + ['enemy_hp' => 0, 'player_hp' => $me->hp]);
                break;
            }
            // Alone, the creature always hits you; together, it picks one of you still standing.
            $standing = array_keys(array_filter($team, fn (Combatant $f) => $f->hp > 0));
            $t = count($team) === 1 ? 0 : $standing[$this->balance->rng()->int(0, count($standing) - 1)];
            $target = $team[$t];
            $back = $this->balance->rollHuntDamage($foe, $target);
            $target->hp -= $back->damage;
            $line[] = $t === 0
                ? ($back->dodged ? "The {$name} swings and you dodge." : "The {$name} hits you for {$back->damage}.")
                : ($back->dodged ? "The {$name} swings at {$target->name}, who dodges." : "The {$name} hits {$target->name} for {$back->damage}.".($target->hp <= 0 ? " {$target->name} falls." : ''));
            // Thorns: the one it hit throws part of the blow straight back.
            if (($thorns = Balance::thorns($target, $back)) > 0) {
                $dealt[$t] += min($thorns, max(0, $foe->hp));
                $foe->hp -= $thorns;
                $line[] = ($t === 0 ? 'Your thorns' : "{$target->name}'s thorns")." hit back for {$thorns}.".($foe->hp <= 0 ? " The {$name} falls." : '');
            }
            $log?->add($foe->hp <= 0 ? 'player_hit' : 'round', implode(' ', $line), $data + ['taken' => $t === 0 ? $back->damage : 0, 'dodged' => $t === 0 && $back->dodged, 'target' => $t === 0 ? null : $target->name, 'thorns' => $thorns, 'player_hp' => max(0, $me->hp), 'enemy_hp' => max(0, $foe->hp)]);
        }

        return ['outcome' => $foe->hp <= 0 ? 'win' : ($me->hp <= 0 ? 'loss' : 'draw'), 'rounds' => $round, 'dealt' => $dealt];
    }

    /**
     * The others in an encounter who fight alongside $c: present, standing,
     * and not $c. Keyed by character id.
     *
     * @return array<int, array{character: Character, boon: array, combatant: Combatant}>
     */
    private function allies(Encounter $e, Character $c): array
    {
        $out = [];
        foreach ($e->present()->where('character_id', '<>', $c->id)->with('character.user', 'character.equipped.item')->get() as $f) {
            $a = $f->character;
            if ($a && $a->hp > 0) {
                $boon = $a->partyBoon();
                $out[$a->id] = ['character' => $a, 'boon' => $boon, 'combatant' => $a->huntCombatant($boon)];
            }
        }

        return $out;
    }

    /**
     * Fights the enemy in your encounter, picking up from whatever health it
     * has left. If it survives it waits, wounded, for you or your allies. When
     * it falls, everyone who did their share is rewarded and party-mates get
     * shared experience.
     */
    public function fight(Character $character): array
    {
        $r = $this->characters->locked($character, function (Character $c) {
            $this->characters->regen($c);
            $e = $this->active($c) ?? throw new GameException('You are not facing anything. Search the wilds first.');
            if ($why = $this->cannotFight($c)) {
                throw new GameException($why);
            }
            $e = Encounter::lockForUpdate()->find($e->id);
            if (! $e->isLive()) {
                throw new GameException('That fight is over.');
            }
            $enemy = $e->enemy;
            $fighter = $e->present()->where('character_id', $c->id)->firstOrFail();

            $boon = $c->partyBoon();
            $me = $c->huntCombatant($boon);
            $hpBefore = (int) $c->hp;
            $foe = $enemy->combatant((int) $e->hp);
            $log = new BattleLog;
            $log->add('start', $e->hp < $e->max_hp
                ? "You engage the wounded {$enemy->name} (level {$enemy->level}, ".number_format($e->hp).' of '.number_format($e->max_hp).' HP left).'
                : "You engage the {$enemy->name} (level {$enemy->level}, ".number_format($enemy->hp).' HP).', ['enemy_id' => $enemy->id]);
            if (array_sum($boon) > 0) {
                $log->add('info', "Your party lends you strength: +{$boon['atk']} attack, +{$boon['def']} defence, +{$boon['hp']} health.", ['party_boon' => $boon]);
            }
            $allies = $this->allies($e, $c);
            if ($allies) {
                $log->add('info', 'Fighting alongside '.implode(' and ', array_map(fn ($a) => $a['character']->name(), $allies)).': everyone strikes each round.');
            }
            $allyFighters = array_map(fn ($a) => $a['combatant'], array_values($allies));
            $allyHpBefore = array_map(fn (Combatant $a) => $a->hp, $allyFighters);
            ['outcome' => $outcome, 'rounds' => $round, 'dealt' => $dealt] = $this->battle($me, $foe, $enemy->name, $log, $allyFighters);

            $fighter->increment('damage', $dealt[0]);
            $fighter->increment('bouts');
            // Allies' blows count toward their share of the spoils; their wounds are applied after this lock is released.
            $allyHp = [];
            foreach (array_keys($allies) as $i => $id) {
                if ($dealt[$i + 1] > 0) {
                    $e->present()->where('character_id', $id)->increment('damage', $dealt[$i + 1]);
                }
                $a = $allies[$id];
                $allyHp[$id] = [$a['character']->hp, $allyHpBefore[$i], $allyFighters[$i]->hp, $a['boon']['hp']];
            }
            $e->hp = max(0, $foe->hp);
            $c->hp = Character::afterBoon($hpBefore, $me->hp, $boon['hp'], $c->effectiveMaxHp());
            EncounterStrike::create([
                'encounter_id' => $e->id, 'character_id' => $c->id, 'outcome' => $outcome, 'rounds' => $round,
                'damage' => $dealt[0], 'taken' => max(0, $hpBefore + $boon['hp'] - max(0, $me->hp)),
                'allies' => array_values(array_filter(array_map(fn ($a, $i) => ['name' => $a['character']->name(), 'damage' => $dealt[$i + 1]], array_values($allies), array_keys(array_values($allies))), fn ($a) => $a['damage'] > 0)),
            ]);
            $rewards = ['silver' => 0, 'xp' => 0, 'gold' => 0, 'items' => []];
            $helpers = [];

            if ($outcome === 'win') {
                $e->status = 'won';
                $e->killer_id = $c->id;
                $e->save();
                $log->add('win', "Victory! You defeated the {$enemy->name} in $round ".($round === 1 ? 'round' : 'rounds').'.');
                [$shares, $pool] = $this->spoils($e, $c, $log);
                $rewards = $this->reward($c, $enemy, $shares[$c->id] * $pool, $me->effects, $log);
                unset($shares[$c->id]);
                $helpers = ['shares' => $shares, 'pool' => $pool];
                $c->encounter_id = null;
                $c->energy = max(0, $c->energy - $this->energyCost($me->effects, true));
            } else {
                $e->expires_at = $this->minutes();
                $e->save();
                $left = number_format($e->hp).' of '.number_format($e->max_hp).' HP';
                if ($outcome === 'loss') {
                    // Dying in a hunt costs all your energy: rest or drink a potion before you go again.
                    $c->energy = 0;
                    $log->add('loss', "Defeat. The {$enemy->name} leaves you for dead, but it is wounded ($left left). You have no energy left: rest or drink an energy potion, then fight on or call for help.", ['energy' => 0]);
                } else {
                    $log->add('draw', "The {$enemy->name} breaks off, wounded ($left left). It's still nearby.");
                    $c->energy = max(0, $c->energy - config('game.energy.search'));
                }
            }
            $c->last_seen_at = now();
            $c->save();

            return ['outcome' => $outcome, 'enemy' => $enemy, 'rounds' => $round, 'rewards' => $rewards, 'log' => $log, 'encounter' => $e, 'helpers' => $helpers, 'ally_hp' => $allyHp];
        });
        // Allies took blows (or healed by lifesteal) in your fight. Applied outside your lock so two
        // allies striking at once can't deadlock; their energy is untouched since they didn't act.
        foreach ($r['ally_hp'] as $id => [$hp, $before, $after, $boonHp]) {
            if (($a = Character::with('equipped.item')->find($id)) && $before !== $after) {
                // Their boon's health takes the blows first, as it does for you.
                $change = Character::afterBoon($hp, $after, $boonHp, $a->effectiveMaxHp()) - $hp;
                $a->hp = max(0, min($a->effectiveMaxHp(), (int) $a->hp + $change));
                $a->save();
            }
        }
        unset($r['ally_hp']);

        $e = $r['encounter'];
        if ($r['outcome'] === 'win') {
            $earned = [$character->id => ['xp' => $r['rewards']['xp'], 'silver' => $r['rewards']['silver']]];
            foreach ($r['helpers']['shares'] as $id => $share) {
                $earned[$id] = $this->rewardHelper($id, $e, $share * $r['helpers']['pool'], $character);
            }
            // Fighters who did too little to share the spoils.
            foreach ($e->present()->whereNotIn('character_id', array_keys($earned))->with('character.user')->get() as $f) {
                Character::whereKey($f->character_id)->where('encounter_id', $e->id)->update(['encounter_id' => null]);
                $this->record($e, $f->character_id, null);
                $this->chat->notify($f->character->user, "The {$r['enemy']->name} fell to {$character->name()}'s blow, but you didn't do enough damage to share the spoils.", [Mention::enemy($r['enemy']), Mention::player($character)]);
                event(new PlayerNotice($f->character->user, 'encounter', ['event' => 'won', 'by' => $character->name(), 'encounter' => $this->summary($e)]));
            }
            $earned = array_filter($earned, fn ($x) => $x['xp'] > 0 || $x['silver'] > 0);
            $shared = $this->parties->shareRewards($earned, $r['enemy']->name, $character->name());
            if ($n = count(array_intersect_key($shared, array_flip(Character::where('party_id', $character->fresh()->party_id ?? 0)->pluck('id')->all())))) {
                $r['log']->add('party', "Your party shares the spoils: {$n} ".($n === 1 ? 'member gets' : 'members get').' '.config('game.party.share_offline_pct').'% of your experience and silver if away, '.config('game.party.share_online_pct').'% if playing.');
            }
        } else {
            $this->tellFighters($e, $character, $r['outcome'] === 'loss' ? 'fell' : 'hit');
        }
        unset($r['helpers']);
        $r['feed'] = EncounterStrike::feed($e);
        $r['encounter'] = $r['outcome'] === 'win' ? null : $this->view($character->fresh(), $e->fresh());

        return $r;
    }

    /**
     * Who shares the spoils and how much silver there is. The killer and the
     * finder always do; others must have dealt a fair share of its health.
     * Silver is split by damage dealt.
     *
     * @return array{0: array<int,float>, 1: int} [character id => share, silver pool]
     */
    private function spoils(Encounter $e, Character $killer, BattleLog $log): array
    {
        $min = (int) ceil($e->max_hp * config('game.encounters.min_damage_pct') / 100);
        $in = $e->present()->get()->filter(fn (EncounterFighter $f) => $f->character_id === $killer->id || $f->character_id === $e->finder_id || $f->damage >= $min);
        $total = max(1, (int) $in->sum('damage'));
        $shares = [];
        foreach ($in as $f) {
            $shares[$f->character_id] = $in->count() === 1 ? 1.0 : $f->damage / $total;
        }
        $enemy = $e->enemy;
        $pool = $this->balance->enemySilver($enemy->level, $enemy->rarity);
        if ($this->balance->rng()->int(1, 100) === 100) {
            $pool *= 20;
            $log->add('jackpot', "Jackpot! The {$enemy->name} was carrying a fortune.");
        }
        if (count($shares) > 1) {
            $log->add('share', 'The spoils are shared between '.count($shares).' fighters. Silver is split by damage dealt; everyone gets full experience and their own loot.');
        }

        return [$shares, $pool];
    }

    /** Silver (scaled by bonuses), experience and a loot roll. Call inside the character's lock. */
    private function reward(Character $c, Enemy $enemy, float $silver, array $effects, BattleLog $log): array
    {
        $silver = (int) round($silver * (1 + ($effects['silver_pct'] ?? 0) / 100));
        $xp = (int) round($enemy->xp() * (1 + ($effects['xp_pct'] ?? 0) / 100));
        $tax = $this->guilds->tax($c, $silver);
        $silver -= $tax;
        $c->silver += $silver;
        $log->add('silver', number_format($silver).' silver gained'.($tax > 0 ? ' ('.number_format($tax).' more went to your guild bank as tax)' : '').'.', ['silver' => $silver, 'guild_tax' => $tax]);
        $gold = $this->goldDrop($enemy);
        if ($gold > 0) {
            $c->gold += $gold;
            $log->add('gold', "The {$enemy->name} was carrying ".$gold.' gold!', ['gold' => $gold]);
        }
        $this->characters->addExp($c, $xp, $log);
        if ($pet = $this->pets->fightXp($c, $xp)) {
            [$petXp, $grew, $petName, $petLevel] = $pet;
            $log->add('pet', "Your {$petName} gains ".number_format($petXp).' pet experience'.($grew ? " and grows to level $petLevel!" : '.'), ['pet_xp' => $petXp, 'pet_level' => $petLevel]);
        }

        return ['silver' => $silver, 'xp' => $xp, 'gold' => $gold, 'items' => $this->loot($c, $enemy, $effects, $log)];
    }

    /** Gold, very rarely: each amount in config game.gold_drops has its own tiny chance. */
    private function goldDrop(Enemy $enemy): int
    {
        $drops = config('game.gold_drops');
        krsort($drops);
        // Rolled in millionths so chances like 0.001% work.
        $roll = $this->balance->rng()->int(1, 100_000_000);
        $acc = 0;
        foreach ($drops as $gold => $pct) {
            $acc += (int) round($pct * 1_000_000);
            if ($roll <= $acc) {
                return (int) $gold;
            }
        }

        return 0;
    }

    /** Rewards someone who helped bring the enemy down. Returns the experience and silver they got. */
    private function rewardHelper(int $id, Encounter $e, float $silver, Character $killer): array
    {
        $enemy = $e->enemy;
        [$rewards, $user] = $this->characters->locked($id, function (Character $c) use ($e, $enemy, $silver) {
            $log = new BattleLog;
            $rewards = $this->reward($c, $enemy, $silver, $c->effects(), $log);
            if ($c->encounter_id === $e->id) {
                $c->encounter_id = null;
            }
            $c->save();

            return [$rewards, $c->user];
        });
        $this->record($e, $id, $rewards);
        $dropped = Item::whereIn('id', array_keys($rewards['items']))->get();
        $items = $dropped->pluck('name')->all();
        $this->chat->notify($user, "⚔️ The {$enemy->name} fell to {$killer->name()}'s blow! You earned ".number_format($rewards['silver']).' silver and '.number_format($rewards['xp']).' experience'.($items ? ', plus '.implode(', ', $items) : '').'.',
            [Mention::enemy($enemy), Mention::player($killer), ...$dropped->map(fn (Item $i) => Mention::item($i))->all()]);
        event(new PlayerNotice($user, 'encounter', ['event' => 'won', 'by' => $killer->name(), 'encounter' => $this->summary($e), 'rewards' => $rewards + ['item_names' => $items]]));

        return ['xp' => $rewards['xp'], 'silver' => $rewards['silver']];
    }

    /**
     * Searches and fights straight away, whatever turns up, then walks away
     * if it survives. Used by bots and tests; players see what they found first.
     */
    public function hunt(Character $character): array
    {
        $this->search($character);
        $r = $this->fight($character);
        if ($r['outcome'] !== 'win') {
            $this->characters->locked($character, fn (Character $c) => ($e = $this->active($c)) ? $this->leave($c, $e) : null);
        }

        return $r;
    }

    /** Rolls and grants loot after a win. Returns [item_id => qty]. */
    private function loot(Character $c, Enemy $enemy, array $effects, BattleLog $log): array
    {
        $got = [];
        $isBot = (bool) $c->user?->is_bot;
        $grant = function (Item $item, string $message, string $type = 'loot') use ($c, $log, &$got, $isBot) {
            if ($isBot && $item->rarity > BotService::MAX_RARITY) {
                return; // bots never own anything above Rare
            }
            $this->inventory->give($c, $item->id);
            $got[$item->id] = ($got[$item->id] ?? 0) + 1;
            $log->add($type, $message, ['item_id' => $item->id, 'rarity' => $item->rarity]);
        };

        if ($this->balance->chance(Balance::lootChance($enemy->rarity, (int) ($effects['loot_pct'] ?? 0)))) {
            $count = $this->balance->lootCount($enemy->rarity);
            for ($i = 0; $i < $count; $i++) {
                if ($item = $this->pickDrop($this->balance->rollDropRarity($enemy->rarity), $enemy->level)) {
                    $grant($item, "The {$enemy->name} drops {$item->name}!");
                    if (! $isBot) {
                        $this->showOff($c, $enemy, $item);
                    }
                }
            }
        }
        if ($this->balance->percent((int) config('game.potion_drop_pct'))) {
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

    /** Rare and better drops join the recent big pulls; Epic and better are announced in world chat. */
    /** Logs a good drop for Recent big pulls, and announces a great one. */
    public function showOff(Character $c, Enemy $enemy, Item $item): void
    {
        if ($item->rarity >= config('game.loot_log_rarity')) {
            LootDrop::create(['character_id' => $c->id, 'enemy_id' => $enemy->id, 'item_id' => $item->id, 'rarity' => $item->rarity]);
        }
        if ($item->rarity >= config('game.announce_drop_rarity')) {
            $c->loadMissing('user');
            $rarity = $item->rarityEnum()->label();
            $mark = $item->rarity >= 6 ? '🌟' : '✨';
            $this->chat->system("{$mark} {$c->name()} looted ".CrateService::article($rarity)." {$rarity} {$item->name} from the {$enemy->name}!", links: [Mention::player($c), Mention::item($item), Mention::enemy($enemy)]);
        }
    }

    /** A random hunt-drop item of $rarity (or lower, if none fits) near $level. */
    public static function pickDrop(int $rarity, int $level): ?Item
    {
        $rarity = Balance::capRarity($rarity, $level);
        $slots = [Slot::Weapon->value, Slot::Shield->value, Slot::Armour->value]; // pets and trinkets come only from caches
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
