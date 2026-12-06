<?php

namespace App\Services\Game;

use App\Events\PlayerNotice;
use App\Game\GameException;
use App\Game\Mention;
use App\Http\Resources\ItemResource;
use App\Models\Character;
use App\Models\Guild;
use App\Models\GuildInvite;
use App\Models\GuildItem;
use App\Models\GuildLog;
use App\Models\GuildWar;
use App\Models\PendingAttack;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Guilds: lasting groups with their own chat. Members can't attack each other;
 * they share a bank (fed by a tax on looted silver) and storage, each limited
 * to the ranks the leader allows. Leaders declare wars on other guilds.
 * Ranks: member < officer < leader. Officers invite and remove members.
 */
class GuildService
{
    public function __construct(
        private readonly CharacterService $characters,
        private readonly InventoryService $inventory,
        private readonly ChatService $chat,
    ) {}

    // ------------------------------------------------------------------
    // Views

    /** Your guild (or null), invites waiting for you, and the guilds of the realm. */
    public function view(Character $c): array
    {
        $c->refresh();
        $g = $c->guild_id ? Guild::with('members.user', 'leader.user')->find($c->guild_id) : null;

        return [
            'guild' => $g ? $this->guildView($g, $c) : null,
            'invites' => $this->fresh(GuildInvite::with('guild', 'inviter.user')->where('character_id', $c->id)->get())
                ->map(fn (GuildInvite $i) => ['id' => $i->id, 'from' => $i->inviter?->name(), 'guild' => $i->guild?->name, 'tag' => $i->guild?->tag, 'members' => Character::where('guild_id', $i->guild_id)->count()])->values(),
            'create_cost' => (int) config('game.guild.create_cost'),
            'guilds' => $this->directory($c),
        ];
    }

    private function guildView(Guild $g, Character $c): array
    {
        $rank = $c->guild_rank;
        $at = fn (string $setting) => Guild::atLeast($rank, $g->{$setting});

        return [
            'id' => $g->id,
            'name' => $g->name,
            'tag' => $g->tag,
            'leader' => $g->leader?->name(),
            'your_rank' => $rank,
            'bank_silver' => (int) $g->bank_silver,
            'tax_pct' => (int) $g->tax_pct,
            'max_tax_pct' => (int) config('game.guild.max_tax_pct'),
            'max_members' => (int) config('game.guild.max_members'),
            'storage_slots' => (int) config('game.guild.storage_slots'),
            'settings' => ['deposit_rank' => $g->deposit_rank, 'withdraw_rank' => $g->withdraw_rank, 'bank_rank' => $g->bank_rank],
            'can' => [
                'invite' => Guild::atLeast($rank, 'officer'),
                'manage' => $rank === 'leader',
                'deposit' => $at('deposit_rank'),
                'withdraw' => $at('withdraw_rank'),
                'bank' => $at('bank_rank'),
            ],
            'members' => $g->members->map(fn (Character $m) => [
                'name' => $m->name(),
                'level' => $m->level,
                'rank' => $m->guild_rank,
                'is_you' => $m->id === $c->id,
                'online' => PartyService::isOnline($m),
                'tax_paid' => (int) $m->guild_tax_paid,
                'joined_at' => $m->guild_joined_at?->toIso8601String(),
            ])->values(),
            'invited' => Guild::atLeast($rank, 'officer') ? $this->fresh(GuildInvite::with('character.user')->where('guild_id', $g->id)->get())->map(fn (GuildInvite $i) => $i->character?->name())->values() : [],
            'storage' => GuildItem::with('item')->where('guild_id', $g->id)->orderBy('item_id')->orderByDesc('plus')->get()->map(fn (GuildItem $s) => [
                'id' => $s->id,
                'quantity' => (int) $s->quantity,
                'item' => (new ItemResource($s->item->copyFrom($s)))->resolve(),
            ])->values(),
            'log' => GuildLog::with('character.user', 'item')->where('guild_id', $g->id)->latest('id')->limit(config('game.guild.log'))->get()->map(fn (GuildLog $l) => [
                'id' => $l->id,
                'who' => $l->character?->name(),
                'action' => $l->action,
                'item' => $l->item ? $l->item->copyFrom($l)->displayName().($l->plus ? " +{$l->plus}" : '') : null,
                'quantity' => (int) $l->quantity,
                'silver' => (int) $l->silver,
                'at' => $l->created_at?->toIso8601String(),
            ])->values(),
            'wars' => GuildWar::with('attacker', 'defender', 'winner')->involving($g->id)
                ->where(fn ($q) => $q->where('status', 'active')->orWhere('updated_at', '>', now()->subDays(3)))
                ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")->latest('id')->limit(10)->get()
                ->map(fn (GuildWar $w) => $this->warView($w, $g->id))->values(),
            'war' => ['hours' => (int) config('game.guild.war.hours'), 'level_range' => (int) config('game.guild.war.level_range'), 'spoils_pct' => (int) config('game.guild.war.spoils_pct')],
        ];
    }

    private function warView(GuildWar $w, int $us): array
    {
        $mine = $w->attacker_id === $us;
        $foe = $mine ? $w->defender : $w->attacker;

        return [
            'id' => $w->id,
            'enemy' => $foe?->name,
            'enemy_tag' => $foe?->tag,
            'declared_by_us' => $mine,
            'our_wins' => (int) ($mine ? $w->attacker_wins : $w->defender_wins),
            'their_wins' => (int) ($mine ? $w->defender_wins : $w->attacker_wins),
            'active' => $w->status === 'active',
            'ends_at' => $w->ends_at->toIso8601String(),
            'result' => $w->status === 'active' ? null : ($w->winner_id === null ? 'draw' : ($w->winner_id === $us ? 'won' : 'lost')),
            'surrendered' => $w->surrendered,
            'spoils' => (int) $w->spoils,
        ];
    }

    /** Every guild, biggest first, with whether you are at war with it. */
    private function directory(Character $c): array
    {
        $atWar = $c->guild_id ? GuildWar::active()->involving($c->guild_id)->get()->flatMap(fn (GuildWar $w) => [$w->attacker_id, $w->defender_id])->unique()->flip() : collect();

        return Guild::withCount('members')->with('leader.user')->orderByDesc('members_count')->orderBy('name')->limit(50)->get()
            ->map(fn (Guild $g) => ['name' => $g->name, 'tag' => $g->tag, 'members' => $g->members_count, 'leader' => $g->leader?->name(), 'is_yours' => $g->id === $c->guild_id, 'at_war' => $g->id !== $c->guild_id && isset($atWar[$g->id])])
            ->values()->all();
    }

    private function fresh($invites)
    {
        return $invites->filter(fn (GuildInvite $i) => $i->created_at->gt(now()->subHours(config('game.guild.invite_hours'))));
    }

    /** Your guild and rank, or an error if you have none (or lack $needed rank). */
    private function mine(Character $c, ?string $needed = null, string $why = ''): Guild
    {
        $c->refresh();
        $g = $c->guild_id ? Guild::find($c->guild_id) : null;
        if (! $g) {
            throw new GameException('You are not in a guild.');
        }
        if ($needed && ! Guild::atLeast($c->guild_rank, $needed)) {
            throw new GameException($why ?: 'Only the guild '.($needed === 'leader' ? 'leader' : 'leader and officers').' can do that.');
        }

        return $g;
    }

    // ------------------------------------------------------------------
    // Founding and membership

    public function create(Character $me, string $name, string $tag): Guild
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        $tag = strtoupper(trim($tag));
        if (! preg_match("/^[\\pL\\pN][\\pL\\pN' -]{1,22}[\\pL\\pN]$/u", $name)) {
            throw new GameException('Guild names are 3 to 24 letters, numbers, spaces, hyphens or apostrophes.');
        }
        if (! preg_match('/^[A-Z0-9]{2,4}$/', $tag)) {
            throw new GameException('A guild tag is 2 to 4 letters or numbers.');
        }
        $cost = (int) config('game.guild.create_cost');

        $guild = $this->characters->locked($me, function (Character $c) use ($name, $tag, $cost) {
            if ($c->guild_id) {
                throw new GameException('Leave your guild before founding another.');
            }
            if (Guild::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists()) {
                throw new GameException("There is already a guild called “{$name}”.");
            }
            if (Guild::where('tag', $tag)->exists()) {
                throw new GameException("The tag [{$tag}] is taken.");
            }
            if ($c->silver < $cost) {
                throw new GameException('Founding a guild costs '.number_format($cost).' silver.');
            }
            $c->silver -= $cost;
            $g = Guild::create(['name' => $name, 'tag' => $tag, 'leader_id' => $c->id]);
            $c->forceFill(['guild_id' => $g->id, 'guild_rank' => 'leader', 'guild_joined_at' => now(), 'guild_tax_paid' => 0])->save();
            GuildInvite::where('character_id', $c->id)->delete();

            return $g;
        });
        $this->chat->system("🏰 {$me->name()} founded the guild {$guild->name} [{$guild->tag}].", links: [Mention::player($me)]);

        return $guild;
    }

    /** Invites $name to your guild (officers and the leader). */
    public function invite(Character $me, string $name): GuildInvite
    {
        $g = $this->mine($me, 'officer', 'Only the guild leader and officers can invite.');
        $user = User::where('name', $name)->first() ?? throw new GameException("There is nobody called “{$name}”.");
        $target = $user->character ?? throw new GameException("There is nobody called “{$name}”.");
        if ($target->id === $me->id) {
            throw new GameException('You are already in your own guild.');
        }
        if ($user->is_bot) {
            throw new GameException("{$user->name} wanders alone and won't join a guild.");
        }
        if ($target->guild_id === $g->id) {
            throw new GameException("{$user->name} is already in your guild.");
        }
        if ($target->guild_id) {
            throw new GameException("{$user->name} is already in a guild.");
        }
        if (Character::where('guild_id', $g->id)->count() >= config('game.guild.max_members')) {
            throw new GameException('Your guild is full ('.config('game.guild.max_members').' members).');
        }
        $invite = GuildInvite::firstOrNew(['guild_id' => $g->id, 'character_id' => $target->id]);
        $invite->inviter_id = $me->id;
        $invite->created_at = now();
        $invite->save();

        $this->chat->notify($user, "{$me->name()} invited you to the guild {$g->name} [{$g->tag}]. Guild members have their own chat, can't attack each other, and share a bank and storage. Accept from the Guild page.", [Mention::player($me)]);
        event(new PlayerNotice($user, 'guild.invite', ['id' => $invite->id, 'from' => $me->name(), 'guild' => $g->name], discord: true));

        return $invite;
    }

    public function accept(Character $me, int $inviteId): Guild
    {
        $g = DB::transaction(function () use ($me, $inviteId) {
            $me = Character::lockForUpdate()->findOrFail($me->id);
            $invite = GuildInvite::where('character_id', $me->id)->find($inviteId);
            if (! $invite || $invite->created_at->lt(now()->subHours(config('game.guild.invite_hours')))) {
                throw new GameException('That invite has expired.');
            }
            $g = Guild::lockForUpdate()->find($invite->guild_id) ?? throw new GameException('That guild has disbanded.');
            if ($me->guild_id) {
                throw new GameException('Leave your guild first.');
            }
            if (Character::where('guild_id', $g->id)->count() >= config('game.guild.max_members')) {
                throw new GameException('That guild is full.');
            }
            $members = Character::where('guild_id', $g->id)->select('id');
            if (PendingAttack::open()->where(fn ($q) => $q->where('attacker_id', $me->id)->whereIn('defender_id', $members)
                ->orWhere(fn ($q) => $q->where('defender_id', $me->id)->whereIn('attacker_id', $members)))->exists()) {
                throw new GameException('Finish your fight with a member of that guild first.');
            }
            $me->forceFill(['guild_id' => $g->id, 'guild_rank' => 'member', 'guild_joined_at' => now(), 'guild_tax_paid' => 0])->save();
            GuildInvite::where('character_id', $me->id)->delete();

            return $g;
        });
        $this->announce($g, "{$me->name()} joined the guild.", [Mention::player($me)]);

        return $g;
    }

    public function decline(Character $me, int $inviteId): void
    {
        GuildInvite::where('character_id', $me->id)->whereKey($inviteId)->delete() || throw new GameException('That invite has expired.');
    }

    /**
     * Leaves your guild. The leader's role passes to the longest-standing
     * officer (or member); the last one out disbands it and keeps what's in
     * the bank and storage.
     */
    public function leave(Character $me): void
    {
        [$guild, $disbanded, $heir] = $this->characters->locked($me, function (Character $c) {
            $g = $c->guild_id ? Guild::lockForUpdate()->find($c->guild_id) : null;
            if (! $g) {
                throw new GameException('You are not in a guild.');
            }
            $c->forceFill(['guild_id' => null, 'guild_rank' => null, 'guild_joined_at' => null, 'guild_tax_paid' => 0]);
            $next = Character::where('guild_id', $g->id)->whereKeyNot($c->id)
                ->orderByRaw("CASE WHEN guild_rank = 'officer' THEN 0 ELSE 1 END")->orderBy('guild_joined_at')->orderBy('id')->first();
            if (! $next) {
                $c->silver += (int) $g->bank_silver;
                foreach (GuildItem::where('guild_id', $g->id)->get() as $s) {
                    $this->inventory->give($c, $s->item_id, (int) $s->quantity, plus: (int) $s->plus, petLevel: (int) $s->pet_level, petXp: (int) $s->pet_xp, suffix: (string) $s->suffix);
                }
                $c->save();
                $g->delete();

                return [$g, true, null];
            }
            $c->save();
            if ($g->leader_id !== $c->id) {
                return [$g, false, null];
            }
            $g->update(['leader_id' => $next->id]);
            $next->forceFill(['guild_rank' => 'leader'])->save();

            return [$g, false, $next];
        });
        if ($disbanded) {
            $this->chat->system("🏰 The guild {$guild->name} [{$guild->tag}] has disbanded.");

            return;
        }
        $this->announce($guild, "{$me->name()} left the guild.".($heir ? " {$heir->name()} now leads it." : ''), array_values(array_filter([Mention::player($me), $heir ? Mention::player($heir) : null])));
    }

    /** Officers remove members; the leader removes anyone. */
    public function kick(Character $me, string $name): void
    {
        $g = $this->mine($me, 'officer', 'Only the guild leader and officers can remove members.');
        $target = User::where('name', $name)->first()?->character;
        if (! $target || $target->guild_id !== $g->id) {
            throw new GameException("{$name} is not in your guild.");
        }
        if ($target->id === $me->id) {
            throw new GameException('Use Leave to leave your own guild.');
        }
        if ($me->guild_rank !== 'leader' && $target->guild_rank !== 'member') {
            throw new GameException('Only the guild leader can remove officers.');
        }
        Character::whereKey($target->id)->where('guild_id', $g->id)->update(['guild_id' => null, 'guild_rank' => null, 'guild_joined_at' => null, 'guild_tax_paid' => 0]);
        $this->chat->notify($target->user, "{$me->name()} removed you from the guild {$g->name}.", [Mention::player($me)]);
        event(new PlayerNotice($target->user, 'guild.updated'));
        $this->announce($g, "{$me->name()} removed {$target->name()} from the guild.", [Mention::player($me), Mention::player($target)]);
    }

    /** The leader promotes or demotes a member; making someone leader hands over the guild. */
    public function setRank(Character $me, string $name, string $rank): void
    {
        $g = $this->mine($me, 'leader');
        if (! in_array($rank, Guild::RANKS, true)) {
            throw new GameException('Unknown rank.');
        }
        $target = User::where('name', $name)->first()?->character;
        if (! $target || $target->guild_id !== $g->id) {
            throw new GameException("{$name} is not in your guild.");
        }
        if ($target->id === $me->id) {
            throw new GameException('Make someone else leader to step down.');
        }
        DB::transaction(function () use ($g, $me, $target, $rank) {
            if ($rank === 'leader') {
                $g->update(['leader_id' => $target->id]);
                Character::whereKey($me->id)->update(['guild_rank' => 'officer']);
            }
            Character::whereKey($target->id)->update(['guild_rank' => $rank]);
        });
        $this->announce($g, match ($rank) {
            'leader' => "{$me->name()} handed the guild to {$target->name()}, who now leads it.",
            'officer' => "{$me->name()} made {$target->name()} an officer.",
            default => "{$target->name()} is a member again.",
        }, [Mention::player($me), Mention::player($target)]);
    }

    /**
     * The leader's settings: tax_pct (taken from members' looted silver into
     * the bank), and the lowest rank that may deposit to storage, withdraw from
     * it, and take silver from the bank.
     *
     * @param  array{tax_pct?: int, deposit_rank?: string, withdraw_rank?: string, bank_rank?: string}  $s
     */
    public function settings(Character $me, array $s): Guild
    {
        $g = $this->mine($me, 'leader');
        $max = (int) config('game.guild.max_tax_pct');
        if (isset($s['tax_pct']) && ($s['tax_pct'] < 0 || $s['tax_pct'] > $max)) {
            throw new GameException("The guild tax can be 0 to {$max}%.");
        }
        foreach (['deposit_rank', 'withdraw_rank', 'bank_rank'] as $k) {
            if (isset($s[$k]) && ! in_array($s[$k], Guild::RANKS, true)) {
                throw new GameException('Unknown rank.');
            }
        }
        $old = (int) $g->tax_pct;
        $g->update(array_intersect_key($s, array_flip(['tax_pct', 'deposit_rank', 'withdraw_rank', 'bank_rank'])));
        if ((int) $g->tax_pct !== $old) {
            $this->announce($g, "{$me->name()} set the guild tax to {$g->tax_pct}% of looted silver.", [Mention::player($me)]);
        } else {
            $this->refreshMembers($g);
        }

        return $g;
    }

    // ------------------------------------------------------------------
    // Bank and storage

    /**
     * The guild's cut of silver a member looted (hunts, raids, PvP). Call
     * inside the character's lock; returns the tax, which the caller keeps
     * back from what the member gets. Saves nothing on the character itself
     * except the running total it paid.
     */
    public function tax(Character $c, int $silver): int
    {
        if (! $c->guild_id || $silver <= 0) {
            return 0;
        }
        $pct = (int) Guild::whereKey($c->guild_id)->value('tax_pct');
        $tax = (int) floor($silver * $pct / 100);
        if ($tax <= 0) {
            return 0;
        }
        Guild::whereKey($c->guild_id)->increment('bank_silver', $tax);
        $c->guild_tax_paid = (int) $c->guild_tax_paid + $tax;

        return $tax;
    }

    public function depositSilver(Character $me, int $amount): void
    {
        $g = $this->mine($me);
        if ($amount <= 0) {
            throw new GameException('Deposit at least 1 silver.');
        }
        $this->characters->locked($me, function (Character $c) use ($g, $amount) {
            if ($c->guild_id !== $g->id) {
                throw new GameException('You are not in that guild.');
            }
            if ($c->silver < $amount) {
                throw new GameException('You do not have that much silver.');
            }
            $c->silver -= $amount;
            $c->save();
            Guild::whereKey($g->id)->increment('bank_silver', $amount);
            GuildLog::create(['guild_id' => $g->id, 'character_id' => $c->id, 'action' => 'deposit_silver', 'silver' => $amount]);
        });
        $this->refreshMembers($g);
    }

    public function withdrawSilver(Character $me, int $amount): void
    {
        $g = $this->mine($me);
        if ($amount <= 0) {
            throw new GameException('Withdraw at least 1 silver.');
        }
        $this->characters->locked($me, function (Character $c) use ($amount) {
            $g = Guild::lockForUpdate()->find($c->guild_id) ?? throw new GameException('You are not in a guild.');
            if (! Guild::atLeast($c->guild_rank, $g->bank_rank)) {
                throw new GameException($this->rankRule($g->bank_rank, 'take silver from the bank'));
            }
            if ($g->bank_silver < $amount) {
                throw new GameException('The guild bank holds only '.number_format($g->bank_silver).' silver.');
            }
            $g->decrement('bank_silver', $amount);
            $c->silver += $amount;
            $c->save();
            GuildLog::create(['guild_id' => $g->id, 'character_id' => $c->id, 'action' => 'withdraw_silver', 'silver' => $amount]);
        });
        $this->refreshMembers($g);
    }

    /** Puts tradeable items from your bags into storage. */
    public function deposit(Character $me, int $itemId, int $qty, int $plus = 0, int $petLevel = 1, int $petXp = 0, string $suffix = ''): void
    {
        $g = $this->mine($me);
        if ($qty <= 0) {
            throw new GameException('Choose how many to deposit.');
        }
        $this->characters->locked($me, function (Character $c) use ($itemId, $qty, $plus, $petLevel, $petXp, $suffix) {
            $g = Guild::lockForUpdate()->find($c->guild_id) ?? throw new GameException('You are not in a guild.');
            if (! Guild::atLeast($c->guild_rank, $g->deposit_rank)) {
                throw new GameException($this->rankRule($g->deposit_rank, 'put items in storage'));
            }
            $copy = ['guild_id' => $g->id, 'item_id' => $itemId, 'plus' => $plus, 'pet_level' => $petLevel, 'pet_xp' => $petXp, 'suffix' => $suffix];
            $row = GuildItem::where($copy)->lockForUpdate()->first();
            if (! $row && GuildItem::where('guild_id', $g->id)->count() >= config('game.guild.storage_slots')) {
                throw new GameException('Guild storage is full ('.config('game.guild.storage_slots').' kinds of item).');
            }
            $this->inventory->take($c, $itemId, $qty, tradeable: true, plus: $plus, petLevel: $petLevel, petXp: $petXp, suffix: $suffix);
            $row ? $row->increment('quantity', $qty) : GuildItem::create($copy + ['quantity' => $qty]);
            GuildLog::create(['guild_id' => $g->id, 'character_id' => $c->id, 'action' => 'deposit', 'item_id' => $itemId, 'plus' => $plus, 'suffix' => $suffix, 'quantity' => $qty]);
        });
        $this->refreshMembers($g);
    }

    /** Takes items from storage into your bags. */
    public function withdraw(Character $me, int $storageId, int $qty): void
    {
        $g = $this->mine($me);
        if ($qty <= 0) {
            throw new GameException('Choose how many to take.');
        }
        $this->characters->locked($me, function (Character $c) use ($storageId, $qty) {
            $g = Guild::lockForUpdate()->find($c->guild_id) ?? throw new GameException('You are not in a guild.');
            if (! Guild::atLeast($c->guild_rank, $g->withdraw_rank)) {
                throw new GameException($this->rankRule($g->withdraw_rank, 'take items from storage'));
            }
            $row = GuildItem::where('guild_id', $g->id)->lockForUpdate()->find($storageId) ?? throw new GameException('That is no longer in storage.');
            if ($row->quantity < $qty) {
                throw new GameException("Storage only holds {$row->quantity} of those.");
            }
            $this->inventory->give($c, $row->item_id, $qty, plus: (int) $row->plus, petLevel: (int) $row->pet_level, petXp: (int) $row->pet_xp, suffix: (string) $row->suffix);
            $row->quantity === $qty ? $row->delete() : $row->decrement('quantity', $qty);
            GuildLog::create(['guild_id' => $g->id, 'character_id' => $c->id, 'action' => 'withdraw', 'item_id' => $row->item_id, 'plus' => $row->plus, 'suffix' => $row->suffix, 'quantity' => $qty]);
        });
        $this->refreshMembers($g);
    }

    private function rankRule(string $rank, string $what): string
    {
        return match ($rank) {
            'leader' => "Only the guild leader can {$what}.",
            'officer' => "Only the guild leader and officers can {$what}.",
            default => "You can't {$what}.",
        };
    }

    // ------------------------------------------------------------------
    // War

    /** The leader declares war on another guild (by name or tag). */
    public function declareWar(Character $me, string $target): GuildWar
    {
        $g = $this->mine($me, 'leader', 'Only the guild leader can declare war.');
        $foe = Guild::whereRaw('LOWER(name) = ?', [mb_strtolower(trim($target))])->first()
            ?? Guild::where('tag', strtoupper(trim($target)))->first()
            ?? throw new GameException("There is no guild called “{$target}”.");
        if ($foe->id === $g->id) {
            throw new GameException('Your guild cannot war with itself.');
        }
        $war = DB::transaction(function () use ($g, $foe) {
            // Both guilds locked, so two leaders declaring at once make one war.
            Guild::whereIn('id', [$g->id, $foe->id])->orderBy('id')->lockForUpdate()->get();
            if (GuildWar::between($g->id, $foe->id)) {
                throw new GameException("You are already at war with {$foe->name}.");
            }

            return GuildWar::create(['attacker_id' => $g->id, 'defender_id' => $foe->id, 'ends_at' => now()->addHours(config('game.guild.war.hours'))]);
        });
        $hours = (int) config('game.guild.war.hours');
        $this->chat->system("⚔ {$g->name} [{$g->tag}] has declared war on {$foe->name} [{$foe->tag}]! For {$hours} hours, every Blood Ranks win between them counts.");
        $this->announce($g, "{$me->name()} declared war on {$foe->name} [{$foe->tag}]. For {$hours} hours you can attack their members up to ".config('game.guild.war.level_range').' levels away; most wins takes '.config('game.guild.war.spoils_pct').'% of the losing bank.', [Mention::player($me)]);
        $this->announce($foe, "{$g->name} [{$g->tag}] has declared war on us! For {$hours} hours you can attack their members up to ".config('game.guild.war.level_range').' levels away; most wins takes '.config('game.guild.war.spoils_pct').'% of the losing bank.');

        return $war;
    }

    /** Your leader gives up a war: the other side wins it now. */
    public function surrender(Character $me, int $warId): void
    {
        $g = $this->mine($me, 'leader', 'Only the guild leader can surrender.');
        $war = GuildWar::active()->involving($g->id)->find($warId) ?? throw new GameException('That war is over.');
        $this->finish($war, $war->attacker_id === $g->id ? $war->defender_id : $war->attacker_id, true);
    }

    /** Ends wars whose time is up. Returns how many. */
    public function endDueWars(): int
    {
        $n = 0;
        foreach (GuildWar::where('status', 'active')->where('ends_at', '<=', now())->get() as $w) {
            $n += $this->finish($w, null, false) ? 1 : 0;
        }

        return $n;
    }

    /** Ends a war: $winnerId when one side surrendered, otherwise the final score decides. */
    private function finish(GuildWar $war, ?int $winnerId, bool $surrendered): bool
    {
        $done = DB::transaction(function () use ($war, &$winnerId, $surrendered) {
            $w = GuildWar::lockForUpdate()->find($war->id);
            if (! $w || $w->status !== 'active') {
                return null;
            }
            if (! $surrendered) {
                $winnerId = $w->attacker_wins === $w->defender_wins ? null : ($w->attacker_wins > $w->defender_wins ? $w->attacker_id : $w->defender_id);
            }
            $guilds = Guild::whereIn('id', [$w->attacker_id, $w->defender_id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $spoils = 0;
            if ($winnerId && ($loser = $guilds[$winnerId === $w->attacker_id ? $w->defender_id : $w->attacker_id] ?? null) && isset($guilds[$winnerId])) {
                $spoils = (int) floor($loser->bank_silver * config('game.guild.war.spoils_pct') / 100);
                if ($spoils > 0) {
                    $loser->decrement('bank_silver', $spoils);
                    $guilds[$winnerId]->increment('bank_silver', $spoils);
                    GuildLog::create(['guild_id' => $loser->id, 'action' => 'war_lost', 'silver' => $spoils]);
                    GuildLog::create(['guild_id' => $winnerId, 'action' => 'war_won', 'silver' => $spoils]);
                }
            }
            $w->update(['status' => 'ended', 'winner_id' => $winnerId, 'surrendered' => $surrendered, 'spoils' => $spoils, 'ends_at' => $surrendered ? now() : $w->ends_at]);

            return [$w, $guilds];
        });
        if (! $done) {
            return false;
        }
        [$w, $guilds] = $done;
        $a = $guilds[$w->attacker_id] ?? null;
        $d = $guilds[$w->defender_id] ?? null;
        if (! $a || ! $d) {
            return true;
        }
        $score = "{$w->attacker_wins}–{$w->defender_wins}";
        if ($winnerId === null) {
            $this->chat->system("⚔ The war between {$a->name} [{$a->tag}] and {$d->name} [{$d->tag}] ended in a draw ({$score}).");
        } else {
            $win = $guilds[$winnerId];
            $lose = $winnerId === $a->id ? $d : $a;
            $how = $surrendered ? "{$lose->name} [{$lose->tag}] surrendered to {$win->name} [{$win->tag}]" : "{$win->name} [{$win->tag}] won the war against {$lose->name} [{$lose->tag}]";
            $this->chat->system("⚔ {$how} ({$score}).".($w->spoils ? ' Spoils: '.number_format($w->spoils).' silver from their bank.' : ''));
        }
        foreach ([$a, $d] as $g) {
            $this->refreshMembers($g);
        }

        return true;
    }

    /** A Blood Ranks fight between two characters ended: scores it if their guilds are at war. */
    public function recordFight(?int $attackerGuild, ?int $defenderGuild, ?int $winnerGuild): void
    {
        if (! $winnerGuild || ! ($w = GuildWar::between($attackerGuild, $defenderGuild))) {
            return;
        }
        $w->increment($winnerGuild === $w->attacker_id ? 'attacker_wins' : 'defender_wins');
    }

    /** Whether two characters' guilds are at war right now. */
    public static function atWar(Character $a, Character $b): bool
    {
        return $a->guild_id && $b->guild_id && GuildWar::between($a->guild_id, $b->guild_id) !== null;
    }

    // ------------------------------------------------------------------

    /**
     * A notice in guild chat, and a refresh of every member's guild page.
     *
     * @param  list<Mention>  $links
     */
    private function announce(Guild $g, string $text, array $links = []): void
    {
        $this->chat->guild($g, $text, $links);
        $this->refreshMembers($g);
    }

    private function refreshMembers(Guild $g): void
    {
        foreach (User::whereIn('id', Character::where('guild_id', $g->id)->pluck('user_id'))->get() as $u) {
            event(new PlayerNotice($u, 'guild.updated'));
        }
    }
}
