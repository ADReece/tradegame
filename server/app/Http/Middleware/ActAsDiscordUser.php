<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets the Discord bot act for a player. The bot authenticates with a Sanctum
 * token that has the 'discord:act' ability and names the Discord user in
 * X-Discord-User-Id; the request then runs as the game account linked to that
 * Discord user. Any other token or a missing header is left untouched.
 */
class ActAsDiscordUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $discordId = $request->header('X-Discord-User-Id');
        $user = $request->user();
        if ($discordId === null || ! $user || ! $user->currentAccessToken() || ! $user->tokenCan('discord:act')) {
            return $next($request);
        }
        if (! preg_match('/^\d{5,25}$/', $discordId)) {
            return response()->json(['message' => 'Bad Discord user id.'], 400);
        }
        $player = User::where('discord_id', $discordId)->first();
        if (! $player) {
            return response()->json([
                'message' => 'This Discord account is not linked to a tradeGame character yet.',
                'error' => 'not_linked',
                'link_url' => rtrim(config('game.client_url'), '/').'/login?discord=1',
            ], 403);
        }
        Auth::setUser($player);
        $request->setUserResolver(fn () => $player);

        return $next($request);
    }
}
