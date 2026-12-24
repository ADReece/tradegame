<?php

namespace App\Http\Controllers\Api\V1;

use App\Game\GameException;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\TransientToken;

/**
 * Personal API tokens, for scripts and other clients. Useful above all for
 * players who sign in with Discord and so have no password. Tokens can only
 * be made or revoked from the website itself (a signed-in browser session),
 * never with another token or through the Discord bot.
 */
#[Group('API Tokens', description: 'Personal Sanctum Bearer tokens for scripts and third-party clients. Creating and revoking tokens requires a browser session.', weight: 25)]
class TokenController extends Controller
{
    public const MAX = 10;

    /**
     * List personal API tokens.
     *
     * Returns metadata (`id`, `name`, `created_at`, `last_used_at`) for all of your tokens; secret token values are never returned here.
     */
    public function index(Request $request): JsonResponse
    {
        return response()->json(['tokens' => $this->list($request)]);
    }

    /**
     * Create a personal API token.
     *
     * Must be called from a signed-in browser session (not another API token). Up to 10 active tokens are allowed; the plain-text `token` value is only shown in this response.
     */
    public function store(Request $request): JsonResponse
    {
        $this->fromWebsite($request);
        $data = $request->validate(['name' => ['required', 'string', 'max:40']]);
        if ($request->user()->tokens()->count() >= self::MAX) {
            throw new GameException('You have '.self::MAX.' tokens already. Revoke one you no longer use first.');
        }
        $token = $request->user()->createToken(trim($data['name']), ['play']);

        return response()->json(['token' => $token->plainTextToken, 'tokens' => $this->list($request)], 201);
    }

    /**
     * Revoke a personal API token.
     *
     * Must be called from a signed-in browser session. Immediately invalidates the specified token.
     */
    public function destroy(Request $request, int $token): JsonResponse
    {
        $this->fromWebsite($request);
        $request->user()->tokens()->whereKey($token)->delete() || abort(404);

        return response()->json(['tokens' => $this->list($request)]);
    }

    private function fromWebsite(Request $request): void
    {
        if (! $request->user()->currentAccessToken() instanceof TransientToken) {
            abort(403, 'Manage API tokens from Settings on the website.');
        }
    }

    private function list(Request $request): array
    {
        return $request->user()->tokens()->latest('id')->get()->map(fn (PersonalAccessToken $t) => [
            'id' => $t->id,
            'name' => $t->name,
            'created_at' => $t->created_at?->toIso8601String(),
            'last_used_at' => $t->last_used_at?->toIso8601String(),
        ])->all();
    }
}
