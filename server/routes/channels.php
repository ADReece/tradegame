<?php

use Illuminate\Support\Facades\Broadcast;

// Whispers to a player arrive on their private channel. Public: chat.world, raids.
Broadcast::channel('users.{id}', fn ($user, $id) => (int) $user->id === (int) $id);
