<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** For the admin insight pages: an hourly economy snapshot, and what each bot turn did. */
    public function up(): void
    {
        Schema::create('economy_snapshots', function (Blueprint $t) {
            $t->id();
            $t->timestamp('taken_at')->index();
            $t->unsignedInteger('humans');
            $t->unsignedInteger('bots');
            $t->unsignedBigInteger('silver_humans');
            $t->unsignedBigInteger('silver_bots');
            $t->unsignedBigInteger('gold_humans');
            $t->unsignedBigInteger('gold_bots');
            $t->unsignedBigInteger('dust_humans');
            $t->unsignedBigInteger('dust_bots');
            $t->decimal('avg_level_humans', 6, 2);
            $t->decimal('avg_level_bots', 6, 2);
            $t->unsignedInteger('gold_price')->nullable(); // last exchange fill, silver per gold
        });
        Schema::create('bot_turns', function (Blueprint $t) {
            $t->id();
            $t->foreignId('character_id')->constrained()->cascadeOnDelete();
            $t->json('actions');
            $t->json('skipped')->nullable();
            $t->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_turns');
        Schema::dropIfExists('economy_snapshots');
    }
};
