<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\CharacterResource;
use App\Models\User;
use App\Services\Game\CharacterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * Accounts. Browsers on the game's own domain get a session cookie (Sanctum
 * SPA auth); other clients (mobile, scripts) pass device_name and get a bearer
 * token back.
 */
class AuthController extends Controller
{
    public function __construct(private readonly CharacterService $characters) {}

    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'regex:/^[A-Za-z0-9_]{3,16}$/', 'unique:users,name'],
            'email' => ['required', 'email:rfc', 'max:190', 'unique:users,email'],
            'password' => ['required', 'string', Password::min(8)],
            'device_name' => ['sometimes', 'string', 'max:60'],
        ], ['name.regex' => 'Names are 3 to 16 letters, numbers or underscores.']);

        $user = DB::transaction(function () use ($data) {
            $user = User::create(['name' => $data['name'], 'email' => strtolower($data['email']), 'password' => $data['password']]);
            $this->characters->createFor($user);

            return $user;
        });

        return $this->signedIn($request, $user, 201);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:190'],
            'password' => ['required', 'string'],
            'device_name' => ['sometimes', 'string', 'max:60'],
        ]);
        $user = User::where('name', $data['name'])->orWhere('email', strtolower($data['name']))->first();
        if (! $user || ! $user->password || $user->is_bot || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['name' => 'Wrong name or password.']);
        }

        return $this->signedIn($request, $user);
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();
        if ($token && method_exists($token, 'delete')) {
            $token->delete();
        } else {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['message' => 'Logged out.']);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'is_admin' => (bool) $user->is_admin, 'discord' => $user->discord_id ? ['username' => $user->discord_username, 'avatar' => $user->discord_avatar] : null],
            'character' => new CharacterResource($user->character->loadMissing('user', 'equipped.item')),
        ]);
    }

    private function signedIn(Request $request, User $user, int $status = 200): JsonResponse
    {
        if ($request->filled('device_name') || ! $request->hasSession()) {
            $token = $user->createToken($request->input('device_name', 'api'), ['play'])->plainTextToken;

            return response()->json(['token' => $token, 'user' => ['id' => $user->id, 'name' => $user->name]], $status);
        }
        Auth::guard('web')->login($user, remember: true);
        $request->session()->regenerate();

        return response()->json(['user' => ['id' => $user->id, 'name' => $user->name]], $status);
    }
}
