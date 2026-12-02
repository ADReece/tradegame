<?php

use Database\Seeders\ContentSeeder;
use Illuminate\Database\Migrations\Migration;

/** Hunt creatures are tougher (see config game.enemy_curve and hunt_combat); refresh their stored stats (raid bosses are unchanged). */
return new class extends Migration
{
    public function up(): void
    {
        (new ContentSeeder)->run();
    }
};
