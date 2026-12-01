<?php

use Database\Seeders\ContentSeeder;
use Illuminate\Database\Migrations\Migration;

/** Hunt creatures use the gentler config('game.enemy_curve'); refresh their stored stats (raid bosses are unchanged). */
return new class extends Migration
{
    public function up(): void
    {
        (new ContentSeeder)->run();
    }
};
