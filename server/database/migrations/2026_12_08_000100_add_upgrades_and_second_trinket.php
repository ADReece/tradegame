<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Workshop upgrades: gear can be +1 to +15. An upgraded copy is its own
 * inventory row (bound to its owner), so the stack key becomes
 * (character, item, plus). Worn gear remembers its plus too. The second
 * trinket is worn in equipped slot 9.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_items', function (Blueprint $t) {
            $t->unsignedTinyInteger('plus')->default(0)->after('item_id');
        });
        Schema::table('inventory_items', function (Blueprint $t) {
            // Add the new key first: it also serves the character_id foreign key.
            $t->unique(['character_id', 'item_id', 'plus']);
        });
        Schema::table('inventory_items', function (Blueprint $t) {
            $t->dropUnique(['character_id', 'item_id']);
        });
        Schema::table('equipped_items', function (Blueprint $t) {
            $t->unsignedTinyInteger('plus')->default(0)->after('item_id');
        });
    }

    public function down(): void
    {
        Schema::table('equipped_items', function (Blueprint $t) {
            $t->dropColumn('plus');
        });
        \Illuminate\Support\Facades\DB::table('equipped_items')->where('slot', 9)->delete();
        \Illuminate\Support\Facades\DB::table('inventory_items')->where('plus', '>', 0)->delete();
        Schema::table('inventory_items', function (Blueprint $t) {
            $t->unique(['character_id', 'item_id']);
        });
        Schema::table('inventory_items', function (Blueprint $t) {
            $t->dropUnique(['character_id', 'item_id', 'plus']);
            $t->dropColumn('plus');
        });
    }
};
