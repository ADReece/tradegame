<?php

namespace App\Console\Commands;

use App\Services\Game\BotService;
use Illuminate\Console\Command;

class SeedBots extends Command
{
    protected $signature = 'game:seed-bots {count=20} {min=1} {max=30}';

    protected $description = 'Create wandering bot players that hunt and fight';

    public function handle(BotService $bots): int
    {
        $min = max(1, (int) $this->argument('min'));
        foreach ($bots->seed((int) $this->argument('count'), $min, max($min, (int) $this->argument('max'))) as $name) {
            $this->line("Created $name");
        }

        return self::SUCCESS;
    }
}
