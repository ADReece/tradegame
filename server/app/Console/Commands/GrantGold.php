<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class GrantGold extends Command
{
    protected $signature = 'game:grant-gold {name} {amount}';

    protected $description = 'Credit gold to a player (support cases, promotions, testing)';

    public function handle(): int
    {
        $user = User::where('name', $this->argument('name'))->first();
        if (! $user?->character) {
            $this->error('No such player.');

            return self::FAILURE;
        }
        $user->character->increment('gold', (int) $this->argument('amount'));
        $this->info("Granted {$this->argument('amount')} gold to {$user->name}.");

        return self::SUCCESS;
    }
}
