<?php

use Database\Seeders\ContentSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Alchemy and expeditions. Reagents (herbs and the like) come home with pets
 * and from expeditions; elixirs brewed from them give timed buffs
 * (character_buffs). An expedition takes the character away for a while:
 * characters.expedition_until says until when, so "can they act?" and "can
 * they be attacked?" stay a column check.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('characters', function (Blueprint $t) {
            $t->timestamp('expedition_until')->nullable()->index();
        });

        Schema::create('expeditions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('character_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('minutes');
            $t->string('currency', 10); // gold or silver
            $t->unsignedBigInteger('cost');
            $t->timestamp('ends_at')->index();
            $t->string('status', 10)->default('away'); // away, returned, recalled
            $t->json('rewards')->nullable();
            $t->timestamp('returned_at')->nullable();
            $t->timestamps();
            $t->index(['character_id', 'status']);
        });

        Schema::create('character_buffs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('character_id')->constrained()->cascadeOnDelete();
            $t->foreignId('item_id')->constrained();
            $t->json('effects');
            $t->timestamp('ends_at')->index();
            $t->timestamps();
            $t->unique(['character_id', 'item_id']);
        });

        // The reagents and elixirs.
        (new ContentSeeder)->run();
    }

    public function down(): void
    {
        Schema::dropIfExists('character_buffs');
        Schema::dropIfExists('expeditions');
        Schema::table('characters', function (Blueprint $t) {
            $t->dropIndex(['expedition_until']);
            $t->dropColumn('expedition_until');
        });
    }
};
