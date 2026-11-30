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
        $character = $request->user()?->character;
        if (! $character) {
            return response()->json(['message' => 'This account has no character.'], 403);
        }
        $character = $this->characters->refresh($character);
        $request->user()->setRelation('character', $character);
        $this->characters->touch($character);

        return $next($request);
    }
}
