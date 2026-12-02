<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A Discord server that added the bot, and the channel it posts to there. */
class DiscordGuild extends Model
{
    protected $fillable = ['guild_id', 'guild_name', 'channel_id', 'world_chat', 'set_by'];

    protected $casts = ['world_chat' => 'boolean'];
}
