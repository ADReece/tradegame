<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DiscordGuild;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Where the bot posts in each Discord server. Only the bot calls these; it
 * checks on its side that whoever ran /setup may manage that server.
 */
class DiscordGuildController extends Controller
{
    private const ID = 'required|string|regex:/^\d{5,25}$/';

    public function index(): JsonResponse
    {
        return response()->json(['guilds' => DiscordGuild::orderBy('id')->get(['guild_id', 'guild_name', 'channel_id', 'world_chat', 'set_by'])]);
    }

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

    public function destroy(string $guild): JsonResponse
    {
        DiscordGuild::where('guild_id', $guild)->delete();

        return response()->json(['ok' => true]);
    }
}
