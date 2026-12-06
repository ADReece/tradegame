<?php

namespace App\Services\Game;

use App\Models\AdminAction;
use App\Models\Character;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Starts the game over: every character, bots included, is replaced by a
 * fresh level 1 with the starter kit. Deleting a character cascades to its
 * items, pets, auctions, trades, exchange orders, attacks and stats. Raids,
 * encounters, parties, guilds (and their chat) and economy history go too. Accounts, chat, balance
 * settings and the admin log stay.
 */
class WipeService
{
    public function __construct(private readonly CharacterService $characters) {}

    /** @return array{characters: int, highest_level: int} what was wiped */
    public function wipe(?User $admin): array
    {
        $summary = ['characters' => Character::count(), 'highest_level' => (int) Character::max('level')];
        // Kept, so dormant players don't count as active (e.g. when sizing the world boss).
        $lastSeen = Character::pluck('last_seen_at', 'user_id')->all();
        DB::transaction(function () use ($admin, $summary, $lastSeen) {
            DB::table('raids')->delete();
            DB::table('characters')->update(['party_id' => null, 'encounter_id' => null]);
            DB::table('encounters')->delete();
            DB::table('parties')->delete();
            DB::table('characters')->update(['guild_id' => null, 'guild_rank' => null, 'guild_joined_at' => null, 'guild_tax_paid' => 0]);
            DB::table('guilds')->delete();
            DB::table('characters')->delete();
            DB::table('economy_snapshots')->delete();
            // The Discord integration account only acts for players; it has no character of its own.
            foreach (User::where('name', '<>', 'discord-bot')->orderBy('id')->get() as $user) {
                $c = $this->characters->createFor($user);
                if (array_key_exists($user->id, $lastSeen)) {
                    $c->forceFill(['last_seen_at' => $lastSeen[$user->id]])->save();
                }
            }
            AdminAction::create(['admin_id' => $admin?->id, 'target_id' => null, 'action' => 'wipe', 'details' => $summary]);
        });
        Cache::flush();

        return $summary;
    }
}
