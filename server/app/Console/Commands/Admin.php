<?php

namespace App\Console\Commands;

use App\Game\GameException;
use App\Models\User;
use App\Services\Game\AdminService;
use Illuminate\Console\Command;

class Admin extends Command
{
    protected $signature = 'game:admin {action : heal, kill, give, promote or demote} {player} {what? : for give: silver, gold or an item key such as key_cache} {amount=1}';

    protected $description = 'Admin tools from the server console: heal, kill or give to a player, or make someone an admin';

    public function handle(AdminService $admin): int
    {
        $name = $this->argument('player');
        try {
            switch ($this->argument('action')) {
                case 'heal':
                    $c = $admin->heal(null, $name);
                    $this->info("Healed {$name}: hp {$c->hp}, energy {$c->energy}.");
                    break;
                case 'kill':
                    $admin->kill(null, $name);
                    $this->info("{$name} has been struck down.");
                    break;
                case 'give':
                    $what = $this->argument('what') ?? throw new GameException('Say what to give: silver, gold or an item key.');
                    $r = $admin->give(null, $name, $what, (int) $this->argument('amount'));
                    $this->info("Gave {$r['amount']} × {$r['what']} to {$name}.");
                    break;
                case 'promote':
                case 'demote':
                    $user = User::where('name', $name)->first() ?? throw new GameException("There is nobody called “{$name}”.");
                    $user->forceFill(['is_admin' => $this->argument('action') === 'promote'])->save();
                    $this->info($user->is_admin ? "{$name} is now an admin." : "{$name} is no longer an admin.");
                    break;
                default:
                    throw new GameException('Unknown action. Use heal, kill, give, promote or demote.');
            }
        } catch (GameException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
