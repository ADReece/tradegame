<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class DiscordBotToken extends Command
{
    protected $signature = 'game:discord-bot-token {--revoke : Revoke existing bot tokens first}';

    protected $description = 'Create the API token the Discord bot uses to act for linked players';

    public function handle(): int
    {
        // "discord-bot" contains a hyphen, so no player can ever register it.
        $bot = User::firstOrCreate(['name' => 'discord-bot'], ['password' => Str::random(60), 'is_bot' => true]);
        if ($this->option('revoke')) {
            $bot->tokens()->delete();
        }
        $token = $bot->createToken('discord-bot', ['discord:act'])->plainTextToken;
        $this->info('Put this in the bot\'s environment as TRADEGAME_API_TOKEN. It is shown once:');
        $this->line($token);

        return self::SUCCESS;
    }
}
