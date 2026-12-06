<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Guild;
use App\Services\Game\GuildService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Guilds: own chat, no attacking each other, a taxed bank, shared storage, and wars. */
class GuildController extends Controller
{
    public function __construct(private readonly GuildService $guilds) {}

    /** Your guild (or null), invites waiting for you, and the realm's guilds. */
    public function show(Request $request): JsonResponse
    {
        return $this->view($request);
    }

    public function create(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:40'], 'tag' => ['required', 'string', 'max:8']]);
        $this->guilds->create($this->character($request), $data['name'], $data['tag']);

        return $this->view($request, 201);
    }

    public function invite(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:40']]);
        $this->guilds->invite($this->character($request), $data['name']);

        return $this->view($request);
    }

    public function accept(Request $request, int $invite): JsonResponse
    {
        $this->guilds->accept($this->character($request), $invite);

        return $this->view($request);
    }

    public function decline(Request $request, int $invite): JsonResponse
    {
        $this->guilds->decline($this->character($request), $invite);

        return $this->view($request);
    }

    public function leave(Request $request): JsonResponse
    {
        $this->guilds->leave($this->character($request));

        return $this->view($request);
    }

    public function kick(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:40']]);
        $this->guilds->kick($this->character($request), $data['name']);

        return $this->view($request);
    }

    /** The leader sets a member's rank: member, officer, or leader (hands over the guild). */
    public function rank(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:40'], 'rank' => ['required', Rule::in(Guild::RANKS)]]);
        $this->guilds->setRank($this->character($request), $data['name'], $data['rank']);

        return $this->view($request);
    }

    /** The leader's settings: tax and who may use storage and the bank. */
    public function settings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'tax_pct' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'deposit_rank' => ['sometimes', Rule::in(Guild::RANKS)],
            'withdraw_rank' => ['sometimes', Rule::in(Guild::RANKS)],
            'bank_rank' => ['sometimes', Rule::in(Guild::RANKS)],
        ]);
        $this->guilds->settings($this->character($request), $data);

        return $this->view($request);
    }

    public function depositSilver(Request $request): JsonResponse
    {
        $data = $request->validate(['amount' => ['required', 'integer', 'min:1']]);
        $this->guilds->depositSilver($this->character($request), $data['amount']);

        return $this->view($request);
    }

    public function withdrawSilver(Request $request): JsonResponse
    {
        $data = $request->validate(['amount' => ['required', 'integer', 'min:1']]);
        $this->guilds->withdrawSilver($this->character($request), $data['amount']);

        return $this->view($request);
    }

    /** Put items from your bags into storage (one copy: same +, pet level and suffix). */
    public function deposit(Request $request): JsonResponse
    {
        $data = $request->validate([
            'item_id' => ['required', 'integer'], 'quantity' => ['required', 'integer', 'min:1'],
            'plus' => ['nullable', 'integer', 'min:0'], 'pet_level' => ['nullable', 'integer', 'min:1'], 'pet_xp' => ['nullable', 'integer', 'min:0'], 'suffix' => ['nullable', 'string', 'max:32'],
        ]);
        $this->guilds->deposit($this->character($request), $data['item_id'], $data['quantity'], (int) ($data['plus'] ?? 0), (int) ($data['pet_level'] ?? 1), (int) ($data['pet_xp'] ?? 0), (string) ($data['suffix'] ?? ''));

        return $this->view($request);
    }

    public function withdraw(Request $request, int $storage): JsonResponse
    {
        $data = $request->validate(['quantity' => ['required', 'integer', 'min:1']]);
        $this->guilds->withdraw($this->character($request), $storage, $data['quantity']);

        return $this->view($request);
    }

    public function declareWar(Request $request): JsonResponse
    {
        $data = $request->validate(['guild' => ['required', 'string', 'max:40']]);
        $this->guilds->declareWar($this->character($request), $data['guild']);

        return $this->view($request);
    }

    public function surrender(Request $request, int $war): JsonResponse
    {
        $this->guilds->surrender($this->character($request), $war);

        return $this->view($request);
    }

    private function view(Request $request, int $status = 200): JsonResponse
    {
        return response()->json($this->guilds->view($this->character($request)), $status);
    }
}
