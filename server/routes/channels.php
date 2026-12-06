<?php

use Illuminate\Support\Facades\Broadcast;
use Laravel\Sanctum\PersonalAccessToken;

// Whispers to a player arrive on their private channel. Public: chat.world, raids.
Broadcast::channel('users.{id}', fn ($user, $id) => (int) $user->id === (int) $id);

// A guild's chat: only its members.
Broadcast::channel('guilds.{id}', fn ($user, $id) => (int) $user->character?->guild_id === (int) $id);

// Attack alerts for players who linked Discord, so the bot can DM them. Only
// the bot's own API token (ability 'discord:act') may listen.
Broadcast::channel('discord.alerts', fn ($user) => $user->currentAccessToken() instanceof PersonalAccessToken && $user->tokenCan('discord:act'));
