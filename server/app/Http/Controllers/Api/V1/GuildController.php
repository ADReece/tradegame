<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Guild;
use App\Services\Game\GuildService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Guilds: own chat, no attacking each other, a taxed bank, shared storage, and wars. */
#[Group('Guilds', description: 'Create and manage guilds, ranks, settings, taxed silver bank, shared item storage, and guild wars.', weight: 60)]
class GuildController extends Controller
{
    public function __construct(private readonly GuildService $guilds) {}

    /**
     * Get guild overview, invites, and realm directory.
     *
     * Returns your guild (or `null`), pending guild invitations, and the list of guilds in the realm.
     */
    public function show(Request $request): JsonResponse
    {
        return $this->view($request);
    }

    /**
     * Create a new guild.
     *
     * Founds a guild with the given `name` and short `tag`, making your character its leader.
     */
    public function create(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:40'], 'tag' => ['required', 'string', 'max:8']]);
        $this->guilds->create($this->character($request), $data['name'], $data['tag']);

        return $this->view($request, 201);
    }

    /**
     * Invite a player to your guild.
     *
     * Sends a guild invitation to the named player.
     */
    public function invite(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:40']]);
        $this->guilds->invite($this->character($request), $data['name']);

        return $this->view($request);
    }

    /**
     * Accept a guild invitation.
     *
     * Joins the guild for the specified invitation ID.
     */
    public function accept(Request $request, int $invite): JsonResponse
    {
        $this->guilds->accept($this->character($request), $invite);

        return $this->view($request);
    }

    /**
     * Decline a guild invitation.
     *
     * Rejects the specified guild invitation.
     */
    public function decline(Request $request, int $invite): JsonResponse
    {
        $this->guilds->decline($this->character($request), $invite);

        return $this->view($request);
    }

    /**
     * Leave your guild.
     *
     * Removes your character from your current guild.
     */
    public function leave(Request $request): JsonResponse
    {
        $this->guilds->leave($this->character($request));

        return $this->view($request);
    }

    /**
     * Kick a member from your guild.
     *
     * Removes the named lower-ranked member from the guild.
     */
    public function kick(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:40']]);
        $this->guilds->kick($this->character($request), $data['name']);

        return $this->view($request);
    }

    /**
     * Change a guild member's rank.
     *
     * Leader action to set a member's rank to `member`, `officer`, or `leader` (transfers leadership).
     */
    public function rank(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:40'], 'rank' => ['required', Rule::in(Guild::RANKS)]]);
        $this->guilds->setRank($this->character($request), $data['name'], $data['rank']);

        return $this->view($request);
    }

    /**
     * Update guild tax and permission settings.
     *
     * Leader action to configure silver tax percentage (`tax_pct`) and minimum ranks for storage deposits/withdrawals and bank access.
     */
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

    /**
     * Deposit silver into the guild bank.
     *
     * Transfers `amount` silver from your character to the guild bank.
     */
    public function depositSilver(Request $request): JsonResponse
    {
        $data = $request->validate(['amount' => ['required', 'integer', 'min:1']]);
        $this->guilds->depositSilver($this->character($request), $data['amount']);

        return $this->view($request);
    }

    /**
     * Withdraw silver from the guild bank.
     *
     * Transfers `amount` silver from the guild bank to your character (subject to `bank_rank` permissions).
     */
    public function withdrawSilver(Request $request): JsonResponse
    {
        $data = $request->validate(['amount' => ['required', 'integer', 'min:1']]);
        $this->guilds->withdrawSilver($this->character($request), $data['amount']);

        return $this->view($request);
    }

    /**
     * Deposit items into guild storage.
     *
     * Moves one or more copies of an item (matching `plus`, `pet_level`, `pet_xp`, and `suffix`) from your bags into shared guild storage.
     */
    public function deposit(Request $request): JsonResponse
    {
        $data = $request->validate([
            'item_id' => ['required', 'integer'], 'quantity' => ['required', 'integer', 'min:1'],
            'plus' => ['nullable', 'integer', 'min:0'], 'pet_level' => ['nullable', 'integer', 'min:1'], 'pet_xp' => ['nullable', 'integer', 'min:0'], 'suffix' => ['nullable', 'string', 'max:32'],
        ]);
        $this->guilds->deposit($this->character($request), $data['item_id'], $data['quantity'], (int) ($data['plus'] ?? 0), (int) ($data['pet_level'] ?? 1), (int) ($data['pet_xp'] ?? 0), (string) ($data['suffix'] ?? ''));

        return $this->view($request);
    }

    /**
     * Withdraw items from guild storage.
     *
     * Moves `quantity` items from the specified guild storage stack into your bags.
     */
    public function withdraw(Request $request, int $storage): JsonResponse
    {
        $data = $request->validate(['quantity' => ['required', 'integer', 'min:1']]);
        $this->guilds->withdraw($this->character($request), $storage, $data['quantity']);

        return $this->view($request);
    }

    /**
     * Declare war on another guild.
     *
     * Initiates a guild war against the named target guild.
     */
    public function declareWar(Request $request): JsonResponse
    {
        $data = $request->validate(['guild' => ['required', 'string', 'max:40']]);
        $this->guilds->declareWar($this->character($request), $data['guild']);

        return $this->view($request);
    }

    /**
     * Surrender an active guild war.
     *
     * Ends the specified guild war in surrender.
     */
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
