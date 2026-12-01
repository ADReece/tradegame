<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin-only routes. Allowed from the website (a signed-in session) and from
 * the Discord bot acting for an admin; never with a personal API token, so a
 * leaked script token cannot be used to hand out gold.
 */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user?->is_admin) {
            return response()->json(['message' => 'Only admins can do that.'], 403);
        }
        if ($user->currentAccessToken() instanceof PersonalAccessToken) {
            return response()->json(['message' => 'Admin actions are not allowed with an API token. Use the website or Discord.'], 403);
        }

        return $next($request);
    }
}
