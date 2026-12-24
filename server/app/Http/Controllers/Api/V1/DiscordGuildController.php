<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DiscordGuild;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Where the bot posts in each Discord server. Only the bot calls these; it
 * checks on its side that whoever ran /setup may manage that server.
 */
#[Group('Discord Bot', description: 'Discord server channel mappings managed exclusively by the Discord bot token (`discord:act` ability).', weight: 120)]
class DiscordGuildController extends Controller
{
    public const ID = 'required|string|regex:/^\d{5,25}$/';

    /**
     * List configured Discord guild channels.
     *
     * Returns all Discord server channel registrations used for raid posts and world chat relaying.
     */
    public function index(): JsonResponse
    {
        return response()->json(['guilds' => DiscordGuild::orderBy('id')->get(['guild_id', 'guild_name', 'channel_id', 'world_chat', 'set_by'])]);
    }

    /**
     * Register or update a Discord guild channel.
     *
     * Creates or updates the posting channel and world-chat relay flag for the given Discord guild snowflake (`{guild}`).
     */
    public function update(Request $request, string $guild): JsonResponse
    {
        abort_unless(preg_match('/^\d{5,25}$/', $guild), 404);
        $data = $request->validate([
            'channel_id' => self::ID,
            'guild_name' => 'nullable|string|max:100',
            'world_chat' => 'boolean',
            'set_by' => 'nullable|string|regex:/^\d{5,25}$/',
        ]);
        $row = DiscordGuild::updateOrCreate(['guild_id' => $guild], $data + ['world_chat' => false]);

        return response()->json(['guild' => $row->only(['guild_id', 'guild_name', 'channel_id', 'world_chat'])]);
    }

    /**
     * Remove a Discord guild channel registration.
     *
     * Deletes the channel mapping for the given Discord guild snowflake (`{guild}`).
     */
    public function destroy(string $guild): JsonResponse
    {
        DiscordGuild::where('guild_id', $guild)->delete();

        return response()->json(['ok' => true]);
    }
}
