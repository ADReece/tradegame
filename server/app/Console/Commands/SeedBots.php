<?php

namespace App\Console\Commands;

use App\Services\Game\BotService;
use Illuminate\Console\Command;

class SeedBots extends Command
{
    protected $signature = 'game:seed-bots {count=20} {min=1} {max=30} {--brackets= : instead, make {count} bots in every bracket of this many levels, from 1 to the level cap}';

    protected $description = 'Create wandering bot players that hunt and fight';

    public function handle(BotService $bots): int
    {
        if ($size = (int) $this->option('brackets')) {
            for ($lo = 1; $lo <= config('game.level_cap'); $lo += $size) {
                $hi = min(config('game.level_cap'), $lo + $size - 1);
                foreach ($bots->seed((int) $this->argument('count'), $lo, $hi) as $name) {
                    $this->line("Levels $lo-$hi: created $name");
                }
            }

            return self::SUCCESS;
        }
        $min = max(1, (int) $this->argument('min'));
        foreach ($bots->seed((int) $this->argument('count'), $min, max($min, (int) $this->argument('max'))) as $name) {
            $this->line("Created $name");
        }

        return self::SUCCESS;
    }
}
