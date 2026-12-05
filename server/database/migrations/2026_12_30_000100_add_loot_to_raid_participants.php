<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What each raider took home when the boss fell ({item_id: quantity}), so everyone can see their results later. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('raid_participants', function (Blueprint $t) {
            $t->json('loot')->nullable()->after('xp');
        });
    }

    public function down(): void
    {
        Schema::table('raid_participants', fn (Blueprint $t) => $t->dropColumn('loot'));
    }
};
