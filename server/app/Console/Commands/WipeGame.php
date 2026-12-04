<?php

namespace App\Console\Commands;

use App\Services\Game\WipeService;
use Illuminate\Console\Command;

class WipeGame extends Command
{
    protected $signature = 'game:wipe {--force : skip the confirmation}';

    protected $description = 'Reset every character to a fresh level 1 and start the game over';

    public function handle(WipeService $wipe): int
    {
        if (! $this->option('force') && ! $this->confirm('This resets every character to level 1 and deletes all items, currency, auctions, trades and raids. Continue?')) {
            return self::FAILURE;
        }
        $r = $wipe->wipe(null);
        $this->info("Wiped {$r['characters']} characters (highest was level {$r['highest_level']}). Everyone starts again at level 1.");

        return self::SUCCESS;
    }
}
