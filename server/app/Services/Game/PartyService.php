<?php

namespace App\Services\Game;

use App\Game\Mention;
use App\Events\PlayerNotice;
use App\Game\GameException;
use App\Models\Character;
use App\Models\Party;
use App\Models\PartyInvite;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Parties: up to five players who share experience. Anyone can invite (a
 * party is made for you if you have none); the leader can remove members;
 * when the leader leaves, the longest-standing member takes over.
 */
class PartyService
{
    public function __construct(
        private readonly CharacterService $characters,
        private readonly ChatService $chat,
        private readonly GuildService $guilds,
    ) {}

    /** Your party (or null) and the invites waiting for you. */
    public function view(Character $c): array
    {
        $c->refresh();
        $party = $c->party_id ? Party::with('members.user', 'members.equipped.item', 'members.encounter.enemy', 'leader.user', 'invites.character.user')->find($c->party_id) : null;

        return [
            'party' => $party ? [
                'id' => $party->id,
                'leader' => $party->leader?->name(),
                'is_leader' => $party->leader_id === $c->id,
                'max_size' => config('game.party.max_size'),
                'share_offline_pct' => config('game.party.share_offline_pct'),
                'share_online_pct' => config('game.party.share_online_pct'),
                'boon_pct' => config('game.party.boon_pct'),
                'boon' => $c->partyBoon(),
                'members' => $party->members->map(fn (Character $m) => [
                    'name' => $m->name(),
                    'level' => $m->level,
                    'hp' => $m->hp,
                    'max_hp' => $m->effectiveMaxHp(),
                    'is_leader' => $m->id === $party->leader_id,
                    'is_you' => $m->id === $c->id,
                    'online' => self::isOnline($m),
                    // What they are fighting right now, so you can go and help.
                    'fighting' => $m->encounter?->isLive() ? [
                        'encounter_id' => $m->encounter->id,
                        'enemy' => $m->encounter->enemy->name,
                        'rarity' => $m->encounter->enemy->rarity,
                        'hp_pct' => (int) floor($m->encounter->hp * 100 / max(1, $m->encounter->max_hp)),
                    ] : null,
                ])->values(),
                'invited' => $this->fresh($party->invites)->map(fn (PartyInvite $i) => $i->character?->name())->values(),
            ] : null,
            'invites' => $this->fresh(PartyInvite::with('party.leader.user', 'inviter.user')->where('character_id', $c->id)->get())
                ->map(fn (PartyInvite $i) => ['id' => $i->id, 'from' => $i->inviter?->name(), 'leader' => $i->party?->leader?->name(), 'members' => Character::where('party_id', $i->party_id)->count()])->values(),
        ];
    }

    private function fresh($invites)
    {
        return $invites->filter(fn (PartyInvite $i) => $i->created_at->gt(now()->subHours(config('game.party.invite_hours'))));
    }

    /** Invites $name to your party, starting one if you have none. */
    public function invite(Character $me, string $name): PartyInvite
    {
        $user = User::where('name', $name)->first() ?? throw new GameException("There is nobody called “{$name}”.");
        $target = $user->character ?? throw new GameException("There is nobody called “{$name}”.");
        if ($target->id === $me->id) {
            throw new GameException('You are already in your own company.');
        }
        if ($user->is_bot) {
            throw new GameException("{$user->name} wanders alone and won't join a party.");
        }

        $invite = DB::transaction(function () use ($me, $target, $user) {
            $me = Character::lockForUpdate()->findOrFail($me->id);
            if (! $me->party_id) {
                $party = Party::create(['leader_id' => $me->id]);
                $me->forceFill(['party_id' => $party->id, 'party_joined_at' => now()])->save();
            }
            if ($target->fresh()->party_id === $me->party_id) {
                throw new GameException("{$user->name} is already in your party.");
            }
            if ($target->fresh()->party_id) {
                throw new GameException("{$user->name} is already in a party.");
            }
            if (Character::where('party_id', $me->party_id)->count() >= config('game.party.max_size')) {
                throw new GameException('Your party is full ('.config('game.party.max_size').' players).');
            }
            $invite = PartyInvite::firstOrNew(['party_id' => $me->party_id, 'character_id' => $target->id]);
            $invite->inviter_id = $me->id;
            $invite->created_at = now();
            $invite->save();

            return $invite;
        });

        $this->chat->notify($user, "{$me->name()} invited you to their party. Party members share the experience and silver from each other's hunts, and lend each other strength. Accept from the Party page.", [Mention::player($me)]);
        event(new PlayerNotice($user, 'party.invite', ['id' => $invite->id, 'from' => $me->name()], discord: true));

        return $invite;
    }

    public function accept(Character $me, int $inviteId): Party
    {
        $party = DB::transaction(function () use ($me, $inviteId) {
            $me = Character::lockForUpdate()->findOrFail($me->id);
            $invite = PartyInvite::where('character_id', $me->id)->find($inviteId);
            if (! $invite || $invite->created_at->lt(now()->subHours(config('game.party.invite_hours')))) {
                throw new GameException('That invite has expired.');
            }
            $party = Party::lockForUpdate()->find($invite->party_id) ?? throw new GameException('That party has broken up.');
            if ($me->party_id) {
                throw new GameException('Leave your current party first.');
            }
            if (Character::where('party_id', $party->id)->count() >= config('game.party.max_size')) {
                throw new GameException('That party is full.');
            }
            $me->forceFill(['party_id' => $party->id, 'party_joined_at' => now()])->save();
            PartyInvite::where('character_id', $me->id)->delete();

            return $party;
        });
        $this->tell($party, $me, "{$me->name()} joined the party.");

        return $party;
    }

    public function decline(Character $me, int $inviteId): void
    {
        PartyInvite::where('character_id', $me->id)->whereKey($inviteId)->delete() || throw new GameException('That invite has expired.');
    }

    /** Leaves your party. The leader's role passes on; the last one out disbands it. */
    public function leave(Character $me): void
    {
        $party = $this->remove($me->id);
        if ($party) {
            $this->tell($party, $me, "{$me->name()} left the party.");
        }
    }

    /** The leader removes someone. */
    public function kick(Character $me, string $name): void
    {
        $target = User::where('name', $name)->first()?->character;
        $me->refresh();
        if (! $me->party_id) {
            throw new GameException('You are not in a party.');
        }
        if (Party::whereKey($me->party_id)->value('leader_id') !== $me->id) {
            throw new GameException('Only the party leader can remove members.');
        }
        if (! $target || $target->party_id !== $me->party_id) {
            throw new GameException("{$name} is not in your party.");
        }
        if ($target->id === $me->id) {
            throw new GameException('Use Leave to leave your own party.');
        }
        $party = $this->remove($target->id);
        $this->chat->notify($target->user, "{$me->name()} removed you from the party.", [Mention::player($me)]);
        event(new PlayerNotice($target->user, 'party.updated'));
        if ($party) {
            $this->tell($party, $target, "{$me->name()} removed {$target->name()} from the party.", [Mention::player($me), Mention::player($target)]);
        }
    }

    /** Takes a character out of their party. Returns the party if it still exists. */
    private function remove(int $characterId): ?Party
    {
        return DB::transaction(function () use ($characterId) {
            $c = Character::lockForUpdate()->findOrFail($characterId);
            if (! $c->party_id) {
                throw new GameException('You are not in a party.');
            }
            $party = Party::lockForUpdate()->findOrFail($c->party_id);
            $c->forceFill(['party_id' => null, 'party_joined_at' => null])->save();
            $next = Character::where('party_id', $party->id)->orderBy('party_joined_at')->orderBy('id')->first();
            if (! $next) {
                $party->delete();

                return null;
            }
            if ($party->leader_id === $c->id) {
                $party->update(['leader_id' => $next->id]);
            }

            return $party;
        });
    }

    /** Whispers every member (except $except) and refreshes their party view. */
    /** @param list<Mention> $links */
    private function tell(Party $party, Character $except, string $text, array $links = []): void
    {
        foreach (Character::with('user')->where('party_id', $party->id)->where('id', '<>', $except->id)->get() as $m) {
            $this->chat->notify($m->user, $text, $links);
            event(new PlayerNotice($m->user, 'party.updated'));
        }
    }

    /** Whether a member counts as online for party shares (did something in the game recently). */
    public static function isOnline(Character $m): bool
    {
        return $m->last_seen_at !== null && $m->last_seen_at->gt(now()->subMinutes(config('game.party.online_minutes')));
    }

    /**
     * Shares the spoils of a won hunt. $earned maps each character who earned
     * something in the fight to their experience and silver; their party-mates
     * who were not in the fight get a share of the most any of them earned:
     * the offline share if they're away, the smaller online share if they're
     * playing (they have the party boon instead).
     *
     * @param  array<int, array{xp:int, silver:int}>  $earned
     * @return array<int, array{xp:int, silver:int, online:bool}> character id => what they got
     */
    public function shareRewards(array $earned, string $enemy, string $hunter): array
    {
        $parties = [];
        foreach (Character::whereIn('id', array_keys($earned))->whereNotNull('party_id')->get(['id', 'party_id']) as $c) {
            $best = $parties[$c->party_id] ?? ['xp' => 0, 'silver' => 0];
            $parties[$c->party_id] = ['xp' => max($best['xp'], $earned[$c->id]['xp']), 'silver' => max($best['silver'], $earned[$c->id]['silver'])];
        }
        $given = [];
        foreach ($parties as $partyId => $best) {
            foreach (Character::with('user')->where('party_id', $partyId)->whereNotIn('id', array_keys($earned))->get() as $member) {
                $online = self::isOnline($member);
                $pct = config($online ? 'game.party.share_online_pct' : 'game.party.share_offline_pct');
                $xp = (int) round($best['xp'] * $pct / 100);
                $silver = (int) round($best['silver'] * $pct / 100);
                if ($xp <= 0 && $silver <= 0) {
                    continue;
                }
                $this->characters->locked($member->id, function (Character $m) use ($xp, $silver) {
                    $m->silver += $silver - $this->guilds->tax($m, $silver);
                    $this->characters->addExp($m, $xp);
                    $m->save();
                });
                $given[$member->id] = ['xp' => $xp, 'silver' => $silver, 'online' => $online];
                event(new PlayerNotice($member->user, 'party.xp', ['xp' => $xp, 'silver' => $silver, 'from' => $hunter, 'enemy' => $enemy]));
            }
        }

        return $given;
    }
}
