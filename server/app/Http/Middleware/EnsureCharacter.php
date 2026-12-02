<?php

namespace App\Http\Middleware;

use App\Services\Game\CharacterService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Requires a player with a character; applies regeneration and marks them active. */
class EnsureCharacter
{
    public function __construct(private readonly CharacterService $characters) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Always read the row: a user object reused between requests can hold a stale one.
        $character = $request->user()?->character()->first();
        if (! $character) {
            return response()->json(['message' => 'This account has no character.'], 403);
        }
        // The row was just read, so only take the lock when regeneration is due.
        $character = $this->characters->regenDue($character)
            ? $this->characters->refresh($character)
            : $character->setRelation('user', $request->user())->load('equipped.item');
        $request->user()->setRelation('character', $character);
        $this->characters->touch($character);

        return $next($request);
    }
}
