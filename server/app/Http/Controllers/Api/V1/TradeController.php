<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\InventoryItemResource;
use App\Http\Resources\PlayerResource;
use App\Http\Resources\TradeOfferResource;
use App\Models\Character;
use App\Models\TradeOffer;
use App\Models\User;
use App\Services\Game\TradeService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Direct trades between players: one player offers items and/or silver for
 * items and/or silver; the other accepts or declines within 24 hours.
 */
#[Group('Direct Trades', description: 'Direct player-to-player escrow trade offers for items and silver, partner search, and tradeable inventory inspection.', weight: 95)]
class TradeController extends Controller
{
    public function __construct(private readonly TradeService $trades) {}

    /**
     * List incoming, outgoing, and past trades.
     *
     * Returns active pending offers sent to you (`incoming`), offers you sent (`outgoing`), and your 20 most recent resolved offers (`history`).
     */
    public function index(Request $request): JsonResponse
    {
        $me = $this->character($request)->id;
        $with = ['lines.item', 'from.user', 'to.user'];
        $pending = TradeOffer::with($with)->where('status', 'pending')->where('expires_at', '>', now())
            ->where(fn ($q) => $q->where('to_id', $me)->orWhere('from_id', $me))->latest('id')->get();

        return response()->json([
            'incoming' => TradeOfferResource::collection($pending->where('to_id', $me)->values()),
            'outgoing' => TradeOfferResource::collection($pending->where('from_id', $me)->values()),
            'history' => TradeOfferResource::collection(TradeOffer::with($with)->where('status', '<>', 'pending')
                ->where(fn ($q) => $q->where('to_id', $me)->orWhere('from_id', $me))->latest('resolved_at')->limit(20)->get()),
        ]);
    }

    /**
     * Search eligible trade partners.
     *
     * Returns up to 8 non-bot players matching `q` (prefix matches first), or the most recently active players when `q` is omitted.
     */
    public function partners(Request $request): JsonResponse
    {
        $q = trim((string) ($request->validate(['q' => ['nullable', 'string', 'max:60']])['q'] ?? ''));
        $me = $this->character($request)->id;
        $like = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q);
        $players = Character::query()->with('user')->select('characters.*')
            ->join('users', 'users.id', '=', 'characters.user_id')
            ->where('characters.id', '<>', $me)->where('users.is_bot', false)
            ->when($q !== '',
                fn ($b) => $b->whereRaw("users.name LIKE ? ESCAPE '!'", ["%{$like}%"])
                    ->orderByRaw("CASE WHEN users.name LIKE ? ESCAPE '!' THEN 0 ELSE 1 END", ["{$like}%"])->orderByRaw('LENGTH(users.name)')->orderBy('users.name'),
                fn ($b) => $b->orderByDesc('characters.last_seen_at')->orderBy('users.name'))
            ->limit(8)->get();

        return response()->json(['players' => PlayerResource::collection($players)]);
    }

    /**
     * Inspect another player's tradeable items.
     *
     * Lists unbound, non-key inventory items owned by the named player so you can pick what to request in a trade offer.
     */
    public function tradeable(string $name): JsonResponse
    {
        $c = User::where('name', $name)->firstOrFail()->character ?? abort(404);
        $rows = $c->inventory()->with('item')->get()->filter(fn ($r) => $r->quantity > $r->bound_quantity && $r->item->slot !== 8)->values();

        return response()->json(['player' => $c->name(), 'items' => InventoryItemResource::collection($rows)]);
    }

    /**
     * Create a direct trade offer.
     *
     * Escrows your offered `give` items and `give_silver` and sends a 24-hour trade offer to `to` requesting `want` items and/or `want_silver`.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'to' => ['required', 'string', 'exists:users,name'],
            'give' => ['array', 'max:'.config('game.trades.max_lines')],
            'give.*.item_id' => ['required', 'integer', 'exists:items,id'],
            'give.*.quantity' => ['required', 'integer', 'min:1', 'max:9999'],
            'give.*.plus' => ['sometimes', 'integer', 'min:0', 'max:'.config('game.workshop.max_plus')],
            'give.*.pet_level' => ['sometimes', 'integer', 'min:1', 'max:'.config('game.pets.max_level')],
            'give.*.pet_xp' => ['sometimes', 'integer', 'min:0'],
            'give.*.suffix' => ['sometimes', 'nullable', 'string', Rule::in(array_keys(config('game.reforge.suffixes')))],
            'want' => ['array', 'max:'.config('game.trades.max_lines')],
            'want.*.item_id' => ['required', 'integer', 'exists:items,id'],
            'want.*.quantity' => ['required', 'integer', 'min:1', 'max:9999'],
            'want.*.plus' => ['sometimes', 'integer', 'min:0', 'max:'.config('game.workshop.max_plus')],
            'want.*.pet_level' => ['sometimes', 'integer', 'min:1', 'max:'.config('game.pets.max_level')],
            'want.*.pet_xp' => ['sometimes', 'integer', 'min:0'],
            'want.*.suffix' => ['sometimes', 'nullable', 'string', Rule::in(array_keys(config('game.reforge.suffixes')))],
            'give_silver' => ['integer', 'min:0'],
            'want_silver' => ['integer', 'min:0'],
            'note' => ['nullable', 'string', 'max:200'],
        ]);
        $sum = function (array $lines) {
            $out = [];
            foreach ($lines as $l) {
                // The same item at different + levels (or pet levels, or suffixes) is a separate line.
                $k = $l['item_id'].':'.(int) ($l['plus'] ?? 0).':'.(int) ($l['pet_level'] ?? 1).':'.(int) ($l['pet_xp'] ?? 0).':'.($l['suffix'] ?? '');
                $out[$k] = ($out[$k] ?? 0) + $l['quantity'];
            }

            return $out;
        };
        $offer = $this->trades->offer(
            $this->character($request), User::where('name', $data['to'])->firstOrFail(),
            $sum($data['give'] ?? []), (int) ($data['give_silver'] ?? 0), $sum($data['want'] ?? []), (int) ($data['want_silver'] ?? 0), $data['note'] ?? null,
        );

        return $this->result($request, ['offer' => new TradeOfferResource($offer->load('lines.item', 'from.user', 'to.user'))], status: 201);
    }

    /**
     * Accept an incoming trade offer.
     *
     * Atomically swaps the offered and requested items/silver between both players.
     */
    public function accept(Request $request, TradeOffer $offer): JsonResponse
    {
        $o = $this->trades->accept($this->character($request), $offer);

        return $this->result($request, ['offer' => new TradeOfferResource($o->load('lines.item', 'from.user', 'to.user'))]);
    }

    /**
     * Decline an incoming trade offer.
     *
     * Rejects the trade offer and returns the sender's escrowed items and silver.
     */
    public function decline(Request $request, TradeOffer $offer): JsonResponse
    {
        $o = $this->trades->decline($this->character($request), $offer);

        return $this->result($request, ['offer' => new TradeOfferResource($o->load('lines.item', 'from.user', 'to.user'))]);
    }

    /**
     * Cancel an outgoing trade offer.
     *
     * Withdraws your pending trade offer and returns your escrowed items and silver.
     */
    public function cancel(Request $request, TradeOffer $offer): JsonResponse
    {
        $o = $this->trades->cancel($this->character($request), $offer);

        return $this->result($request, ['offer' => new TradeOfferResource($o->load('lines.item', 'from.user', 'to.user'))]);
    }
}
