<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\Game\PartyService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Parties: invite friends, and share experience from each other's hunts. */
#[Group('Parties', description: 'Form cooperative hunting parties, manage invites, and share hunt experience.', weight: 55)]
class PartyController extends Controller
{
    public function __construct(private readonly PartyService $parties) {}

    /**
     * Get your current party and pending invites.
     *
     * Returns your active party (or `null`) and any incoming party invitations waiting for a response.
     */
    public function show(Request $request): JsonResponse
    {
        return response()->json($this->parties->view($this->character($request)));
    }

    /**
     * Invite a player to your party.
     *
     * Sends a party invite to another player by name, creating a new party if you are not already in one.
     */
    public function invite(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:40']]);
        $this->parties->invite($this->character($request), $data['name']);

        return response()->json($this->parties->view($this->character($request)));
    }

    /**
     * Accept a party invite.
     *
     * Joins the party associated with the specified invitation ID.
     */
    public function accept(Request $request, int $invite): JsonResponse
    {
        $this->parties->accept($this->character($request), $invite);

        return response()->json($this->parties->view($this->character($request)));
    }

    /**
     * Decline a party invite.
     *
     * Rejects and removes the specified party invitation.
     */
    public function decline(Request $request, int $invite): JsonResponse
    {
        $this->parties->decline($this->character($request), $invite);

        return response()->json($this->parties->view($this->character($request)));
    }

    /**
     * Leave your current party.
     *
     * Removes your character from your current party, disbanding it if no members remain.
     */
    public function leave(Request $request): JsonResponse
    {
        $this->parties->leave($this->character($request));

        return response()->json($this->parties->view($this->character($request)));
    }

    /**
     * Kick a member from your party.
     *
     * Party-leader action that removes the named player from the party.
     */
    public function kick(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:40']]);
        $this->parties->kick($this->character($request), $data['name']);

        return response()->json($this->parties->view($this->character($request)));
    }
}
