<?php

use Database\Seeders\ContentSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Loads the game's items and enemies as part of migrating, so a fresh deploy
 * has a playable world without a separate seeding step. Content changes later
 * ship as new migrations that call the (idempotent) seeder again.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new ContentSeeder)->run();
    }
};
