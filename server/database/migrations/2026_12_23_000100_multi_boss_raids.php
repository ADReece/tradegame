<?php

use Database\Seeders\ContentSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Raids by tier, each a run of bosses fought in turn, with their own bosses
 * and loot: raid_tier marks raid bosses and raid gear, a raid remembers its
 * bosses (stages) and which one is up, and raiders' damage is also kept per
 * boss so each kill pays out on its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enemies', function (Blueprint $t) {
            $t->unsignedTinyInteger('raid_tier')->nullable()->after('is_boss');
        });
        Schema::table('items', function (Blueprint $t) {
            $t->unsignedTinyInteger('raid_tier')->nullable()->after('crate_tier');
        });
        Schema::table('raids', function (Blueprint $t) {
            $t->unsignedTinyInteger('tier')->nullable()->after('kind');
            $t->unsignedTinyInteger('stage')->default(0)->after('enemy_id');
            $t->json('stages')->nullable()->after('stage');
            $t->dropUnique(['kind', 'scheduled_for']);
            $t->unique(['kind', 'scheduled_for', 'tier']);
        });
        Schema::table('raid_participants', function (Blueprint $t) {
            $t->unsignedBigInteger('stage_damage')->default(0)->after('damage');
            // What each raider has earned so far, boss by boss, for the results.
            $t->unsignedBigInteger('silver')->default(0)->after('hits');
            $t->unsignedBigInteger('xp')->default(0)->after('silver');
        });

        // Unguarded: models remember their columns from before raid_tier existed and would drop it.
        Model::unguarded(fn () => (new ContentSeeder)->run());
    }

    public function down(): void
    {
        Schema::table('raid_participants', fn (Blueprint $t) => $t->dropColumn(['stage_damage', 'silver', 'xp']));
        Schema::table('raids', function (Blueprint $t) {
            $t->dropUnique(['kind', 'scheduled_for', 'tier']);
            $t->unique(['kind', 'scheduled_for']);
            $t->dropColumn(['tier', 'stage', 'stages']);
        });
        Schema::table('items', fn (Blueprint $t) => $t->dropColumn('raid_tier'));
        Schema::table('enemies', fn (Blueprint $t) => $t->dropColumn('raid_tier'));
    }
};
