<?php

namespace App\Services\Game;

use App\Models\AdminAction;
use App\Models\Character;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Starts the game over: every character, bots included, is replaced by a
 * fresh level 1 with the starter kit. Every character-owned table, raids,
 * encounters, parties, guilds (and their chat) and economy history are cleared.
 * Accounts, world/DM chat, balance settings and the admin log stay.
 */
class WipeService
{
    /**
     * Tables cleared completely on wipe, in child-before-parent order.
     * MySQL/MariaDB truncates these in milliseconds instead of doing row-by-row
     * InnoDB ON DELETE CASCADE across hundreds of thousands of rows; other
     * drivers delete them leaf-first inside the transaction.
     *
     * @var list<string>
     */
    public const WIPED_TABLES = [
        'encounter_strikes',
        'encounter_fighters',
        'encounters',
        'exchange_fills',
        'exchange_orders',
        'raid_strikes',
        'raid_participants',
        'raids',
        'trade_offer_items',
        'trade_offers',
        'guild_wars',
        'guild_logs',
        'guild_items',
        'guild_invites',
        'guilds',
        'party_invites',
        'parties',
        'pending_attacks',
        'attack_logs',
        'bot_turns',
        'item_upgrades',
        'inventory_items',
        'equipped_items',
        'character_buffs',
        'expeditions',
        'loot_drops',
        'daily_stats',
        'crate_openings',
        'parcels',
        'auctions',
        'pet_missions',
        'economy_snapshots',
        'characters',
    ];

    public function __construct(private readonly CharacterService $characters) {}

    /** @return array{characters: int, highest_level: int} what was wiped */
    public function wipe(?User $admin): array
    {
        $summary = ['characters' => Character::count(), 'highest_level' => (int) Character::max('level')];
        // Kept, so dormant players don't count as active (e.g. when sizing the world boss).
        $lastSeen = Character::pluck('last_seen_at', 'user_id')->all();

        $recreate = function () use ($admin, $summary, $lastSeen): void {
            // The Discord integration account only acts for players; it has no character of its own.
            // Skip any account that registered mid-wipe and already received a fresh character.
            foreach (User::where('name', '<>', 'discord-bot')->whereDoesntHave('character')->orderBy('id')->get() as $user) {
                $c = $this->characters->createFor($user);
                if (array_key_exists($user->id, $lastSeen)) {
                    $c->forceFill(['last_seen_at' => $lastSeen[$user->id]])->save();
                }
            }
            AdminAction::create(['admin_id' => $admin?->id, 'target_id' => null, 'action' => 'wipe', 'details' => $summary]);
        };

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) && DB::transactionLevel() === 0) {
            // Preserve auction IDs past the pre-wipe high-water mark so stale browser
            // tabs cannot buy a replacement listing that reused an old auction ID.
            $nextAuctionId = (int) DB::table('auctions')->max('id') + 1;
            // TRUNCATE implicitly commits in MySQL, so it must run outside a transaction.
            // Truncate domain parents before their own children (so concurrent strikes
            // cannot leave rows for a reused raid/guild ID), and truncate `characters`
            // last (after `inventory_items`/`equipped_items`) so a mid-wipe registration
            // neither inherits recycled-ID inventory nor loses its starter gear.
            $truncateOrder = [...array_reverse(array_slice(self::WIPED_TABLES, 0, -1)), 'characters'];
            Schema::disableForeignKeyConstraints();
            try {
                foreach ($truncateOrder as $table) {
                    DB::table($table)->truncate();
                }
            } finally {
                Schema::enableForeignKeyConstraints();
            }
            if ($nextAuctionId > 1) {
                DB::statement("ALTER TABLE `auctions` AUTO_INCREMENT = $nextAuctionId");
            }
            DB::table('chat_messages')->whereNotNull('guild_id')->delete();
            DB::transaction($recreate);
        } else {
            DB::transaction(function () use ($recreate) {
                DB::table('chat_messages')->whereNotNull('guild_id')->delete();
                DB::table('characters')->update([
                    'party_id' => null,
                    'encounter_id' => null,
                    'guild_id' => null,
                    'guild_rank' => null,
                    'guild_joined_at' => null,
                    'guild_tax_paid' => 0,
                ]);
                foreach (self::WIPED_TABLES as $table) {
                    DB::table($table)->delete();
                }
                $recreate();
            });
        }

        Cache::flush();

        return $summary;
    }
}
