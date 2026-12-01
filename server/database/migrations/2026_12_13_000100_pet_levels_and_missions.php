<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pets have their own level (1-20) and pet experience, which travel with each
 * copy wherever it goes: bags, worn, auctions, trades and missions. Identical
 * copies still stack, so the stack key becomes (character, item, plus,
 * pet_level, pet_xp). Pet missions hold a pet away for a while and bring
 * back loot.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['inventory_items', 'equipped_items', 'auctions', 'trade_offer_items'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->unsignedTinyInteger('pet_level')->default(1)->after('plus');
                $t->unsignedInteger('pet_xp')->default(0)->after('pet_level');
            });
        }
        Schema::table('inventory_items', function (Blueprint $t) {
            $t->unique(['character_id', 'item_id', 'plus', 'pet_level', 'pet_xp'], 'inventory_copy_unique');
        });
        Schema::table('inventory_items', function (Blueprint $t) {
            $t->dropUnique(['character_id', 'item_id', 'plus']);
        });

        Schema::create('pet_missions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('character_id')->constrained()->cascadeOnDelete();
            $t->foreignId('item_id')->constrained();
            $t->unsignedTinyInteger('plus')->default(0);
            $t->unsignedTinyInteger('pet_level')->default(1);
            $t->unsignedInteger('pet_xp')->default(0);
            $t->boolean('bound')->default(false);
            $t->unsignedSmallInteger('minutes');
            $t->timestamp('ends_at')->index();
            $t->string('status', 10)->default('away'); // away, returned
            $t->json('rewards')->nullable();
            $t->timestamp('returned_at')->nullable();
            $t->timestamps();
            $t->index(['character_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pet_missions');
        DB::table('inventory_items')->where('pet_level', '>', 1)->orWhere('pet_xp', '>', 0)->delete();
        Schema::table('inventory_items', function (Blueprint $t) {
            $t->unique(['character_id', 'item_id', 'plus']);
        });
        Schema::table('inventory_items', function (Blueprint $t) {
            $t->dropUnique('inventory_copy_unique');
        });
        foreach (['inventory_items', 'equipped_items', 'auctions', 'trade_offer_items'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn(['pet_level', 'pet_xp']));
        }
    }
};
