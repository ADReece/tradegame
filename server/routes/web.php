<?php

use App\Http\Controllers\DiscordAuthController;
use Illuminate\Support\Facades\Route;

Route::get('/auth/discord/redirect', [DiscordAuthController::class, 'redirect'])->name('discord.redirect');
Route::get('/auth/discord/callback', [DiscordAuthController::class, 'callback'])->name('discord.callback');
