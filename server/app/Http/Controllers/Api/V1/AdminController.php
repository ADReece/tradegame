<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\CharacterResource;
use App\Models\Character;
use App\Services\Game\AdminService;
use App\Services\Game\WipeService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Admin tools. Guarded by the 'admin' middleware. */
#[Group('Admin — Players & World', description: 'Admin player management, item/currency grants, and full realm wipe. Requires an admin browser session or Discord bot impersonation (no personal API tokens).', weight: 130)]
class AdminController extends Controller
{
    public function __construct(private readonly AdminService $admin) {}

    /**
     * List all players, giftables, and admin audit log.
     *
     * Returns every character with HP/energy/currency balances, giftable items/currencies, grant limits, and recent admin actions.
     */
    public function index(): JsonResponse
    {
        $players = Character::whereHas('user', fn ($q) => $q->notExchangeBroker())
            ->with('user:id,name,is_bot,is_admin', 'equipped.item')->get()
            ->sortBy(fn (Character $c) => [(int) $c->user->is_bot, strtolower($c->user->name)])
            ->map(fn (Character $c) => [
                'name' => $c->user->name,
                'level' => $c->level,
                'hp' => $c->hp,
                'max_hp' => $c->effectiveMaxHp(),
                'energy' => $c->energy,
                'max_energy' => $c->max_energy,
                'silver' => (int) $c->silver,
                'gold' => (int) $c->gold,
                'is_bot' => (bool) $c->user->is_bot,
                'is_admin' => (bool) $c->user->is_admin,
            ])->values();

        return response()->json(['players' => $players, 'giftables' => $this->admin->giftables(), 'limits' => AdminService::LIMITS, 'log' => $this->admin->log()]);
    }

    /**
     * Restore a player to full health and energy.
     *
     * Admin action that heals the named player to maximum HP and energy and logs the action.
     */
    public function heal(Request $request): JsonResponse
    {
        $c = $this->admin->heal($request->user(), $request->validate(['player' => ['required', 'string']])['player']);

        return $this->done($request, "Healed {$c->name()} to full health and energy.");
    }

    /**
     * Strike down a player.
     *
     * Admin action that reduces the named player to 0 HP and logs the action.
     */
    public function kill(Request $request): JsonResponse
    {
        $c = $this->admin->kill($request->user(), $request->validate(['player' => ['required', 'string']])['player']);

        return $this->done($request, "{$c->name()} has been struck down.");
    }

    /**
     * Grant currency or items to a player.
     *
     * Admin action that gives `amount` of `what` (currency or giftable item key) to `player`, subject to configured admin grant limits.
     */
    public function give(Request $request): JsonResponse
    {
        $data = $request->validate(['player' => ['required', 'string'], 'what' => ['required', 'string', 'max:64'], 'amount' => ['required', 'integer', 'min:1']]);
        $r = $this->admin->give($request->user(), $data['player'], $data['what'], (int) $data['amount']);

        return $this->done($request, 'Gave '.number_format($r['amount'])." × {$r['what']} to {$r['character']->name()}.");
    }

    /**
     * Wipe the realm and reset all characters to level 1.
     *
     * Destructive admin action allowed only from a browser session (Bearer tokens are rejected with `403`). Requires `confirm: "WIPE"`.
     */
    public function wipe(Request $request, WipeService $wipe): JsonResponse
    {
        if ($request->bearerToken()) {
            return response()->json(['message' => 'The game can only be wiped from the website.'], 403);
        }
        $request->validate(['confirm' => ['required', 'string', 'in:WIPE']], ['confirm.in' => 'Type WIPE to confirm.']);
        $r = $wipe->wipe($request->user());

        return response()->json(['message' => "Wiped {$r['characters']} characters. Everyone starts again at level 1.", 'wiped' => $r]);
    }

    private function done(Request $request, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'character' => new CharacterResource($request->user()->character->fresh()->load('user', 'equipped.item')), 'log' => $this->admin->log(5)]);
    }
}
