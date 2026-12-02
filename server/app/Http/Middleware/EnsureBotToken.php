<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/** Only the Discord bot's own API token (ability 'discord:act') gets through. */
class EnsureBotToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || ! $user->currentAccessToken() instanceof PersonalAccessToken || ! $user->tokenCan('discord:act')) {
            return response()->json(['message' => 'Only the Discord bot may do that.'], 403);
        }

        return $next($request);
    }
}
