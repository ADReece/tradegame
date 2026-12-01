<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\Game\PartyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Parties: invite friends, and share experience from each other's hunts. */
class PartyController extends Controller
{
    public function __construct(private readonly PartyService $parties) {}

    /** Your party (or null) and invites waiting for you. */
    public function show(Request $request): JsonResponse
    {
        return response()->json($this->parties->view($this->character($request)));
    }

    /** Invite a player by name. Starts a party if you are not in one. */
    public function invite(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:40']]);
        $this->parties->invite($this->character($request), $data['name']);

        return response()->json($this->parties->view($this->character($request)));
    }

    public function accept(Request $request, int $invite): JsonResponse
    {
        $this->parties->accept($this->character($request), $invite);

        return response()->json($this->parties->view($this->character($request)));
    }

    public function decline(Request $request, int $invite): JsonResponse
    {
        $this->parties->decline($this->character($request), $invite);

        return response()->json($this->parties->view($this->character($request)));
    }

    public function leave(Request $request): JsonResponse
    {
        $this->parties->leave($this->character($request));

        return response()->json($this->parties->view($this->character($request)));
    }

    /** The leader removes a member. */
    public function kick(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:40']]);
        $this->parties->kick($this->character($request), $data['name']);

        return response()->json($this->parties->view($this->character($request)));
    }
}
