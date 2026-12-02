<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The channel each Discord server picked for the bot's public posts. */
    public function up(): void
    {
        Schema::create('discord_guilds', function (Blueprint $t) {
            $t->id();
            $t->string('guild_id', 25)->unique();
            $t->string('guild_name', 100)->nullable();
            $t->string('channel_id', 25);
            $t->boolean('world_chat')->default(false);
            $t->string('set_by', 25)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discord_guilds');
    }
};
