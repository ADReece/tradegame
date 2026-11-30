<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Game\CharacterService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Throwable;

/**
 * "Log in with Discord". Signs in the player linked to the Discord account,
 * links Discord to the signed-in player (?intent=link), or creates a new
 * player. After this, the Discord bot can act for them.
 */
class DiscordAuthController
{
    public function __construct(private readonly CharacterService $characters) {}

    public function redirect(Request $request): RedirectResponse
    {
        if (! config('services.discord.client_id')) {
            return $this->back('discord_not_configured');
        }
        $request->session()->put('discord_intent', $request->query('intent') === 'link' ? 'link' : 'login');

        return Socialite::driver('discord')->scopes(['identify'])->redirect();
    }

    public function callback(Request $request): RedirectResponse
    {
        try {
            $d = Socialite::driver('discord')->user();
        } catch (Throwable) {
            return $this->back('discord_failed');
        }
        $intent = $request->session()->pull('discord_intent', 'login');
        $profile = ['discord_id' => (string) $d->getId(), 'discord_username' => $d->getNickname() ?? $d->getName(), 'discord_avatar' => $d->getAvatar()];
        $existing = User::where('discord_id', $profile['discord_id'])->first();

        if ($intent === 'link' && ($me = Auth::guard('web')->user())) {
            if ($existing && $existing->id !== $me->id) {
                return $this->back('discord_taken');
            }
            $me->update($profile);

            return $this->back(null, 'linked=1');
        }

        $user = $existing ?? DB::transaction(function () use ($profile) {
            $user = User::create($profile + ['name' => $this->freeName($profile['discord_username'] ?? 'Adventurer')]);
            $this->characters->createFor($user);

            return $user;
        });
        if ($existing) {
            $existing->update($profile);
        }
        Auth::guard('web')->login($user, remember: true);
        $request->session()->regenerate();

        return $this->back(null, $existing ? 'welcome=1' : 'new=1');
    }

    /** A valid, unused player name based on the Discord name. */
    private function freeName(string $from): string
    {
        $base = substr(preg_replace('/[^A-Za-z0-9_]/', '', Str::ascii($from)) ?: 'Adventurer', 0, 12);
        $base = strlen($base) < 3 ? 'Adventurer' : $base;
        $name = $base;
        while (User::where('name', $name)->exists()) {
            $name = $base.random_int(100, 9999);
        }

        return $name;
    }

    private function back(?string $error, string $query = ''): RedirectResponse
    {
        $url = rtrim(config('game.client_url'), '/').'/'.($error ? 'login?error='.$error : '?'.$query);

        return redirect()->away($url);
    }
}
