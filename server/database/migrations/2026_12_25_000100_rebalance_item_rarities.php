<?php

use Database\Seeders\ContentSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration;

/**
 * Reseeds content for the rarity rebalance: no Epics below level 30, no
 * Legendaries or Mythics below 65 (config game.rarity_min_level), and lower
 * Legendary and Mythic stats. Existing low-level Epic and Legendary items
 * become the rarest that exists at their level, with stats to match.
 */
return new class extends Migration
{
    public function up(): void
    {
        Model::unguarded(fn () => (new ContentSeeder)->run());
    }

    public function down(): void
    {
        // Content only; nothing to undo.
    }
};
