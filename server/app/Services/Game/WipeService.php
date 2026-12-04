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
 * encounters, parties and economy history go too. Accounts, chat, balance
 * settings and the admin log stay.
 */
class WipeService
{
    public function __construct(private readonly CharacterService $characters) {}

    /** @return array{characters: int, highest_level: int} what was wiped */
    public function wipe(?User $admin): array
    {
        $summary = ['characters' => Character::count(), 'highest_level' => (int) Character::max('level')];
        DB::transaction(function () use ($admin, $summary) {
            DB::table('raids')->delete();
            DB::table('characters')->update(['party_id' => null, 'encounter_id' => null]);
            DB::table('encounters')->delete();
            DB::table('parties')->delete();
            DB::table('characters')->delete();
            DB::table('economy_snapshots')->delete();
            // The Discord integration account only acts for players; it has no character of its own.
            foreach (User::where('name', '<>', 'discord-bot')->orderBy('id')->get() as $user) {
                $this->characters->createFor($user);
            }
            AdminAction::create(['admin_id' => $admin?->id, 'target_id' => null, 'action' => 'wipe', 'details' => $summary]);
        });
        Cache::flush();

        return $summary;
    }
}
