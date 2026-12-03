<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reforging: a weapon, shield or armour copy can carry a random suffix
 * ("of the Bear", a key into config game.reforge.suffixes). Like the + level
 * it travels with each copy through bags, worn gear, auctions and trades, so
 * the stack key becomes (character, item, plus, pet_level, pet_xp, suffix).
 * '' means no suffix: an empty string rather than NULL so the unique key
 * still merges plain copies (NULLs never collide in a unique index).
 */
return new class extends Migration
{
    private const TABLES = ['inventory_items', 'equipped_items', 'auctions', 'trade_offer_items'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->string('suffix', 32)->default('')->after('pet_xp'));
        }
        Schema::table('inventory_items', function (Blueprint $t) {
            // Add the new key first: it also serves the character_id foreign key.
            $t->unique(['character_id', 'item_id', 'plus', 'pet_level', 'pet_xp', 'suffix'], 'inventory_copy_suffix_unique');
        });
        Schema::table('inventory_items', fn (Blueprint $t) => $t->dropUnique('inventory_copy_unique'));
    }

    public function down(): void
    {
        // Suffixed copies fold back into their plain stacks rather than vanish.
        foreach (DB::table('inventory_items')->where('suffix', '<>', '')->get() as $row) {
            $plain = DB::table('inventory_items')->where(['character_id' => $row->character_id, 'item_id' => $row->item_id, 'plus' => $row->plus, 'pet_level' => $row->pet_level, 'pet_xp' => $row->pet_xp, 'suffix' => '']);
            if ($plain->exists()) {
                $plain->update(['quantity' => DB::raw('quantity + '.(int) $row->quantity), 'bound_quantity' => DB::raw('bound_quantity + '.(int) $row->bound_quantity)]);
                DB::table('inventory_items')->where('id', $row->id)->delete();
            } else {
                DB::table('inventory_items')->where('id', $row->id)->update(['suffix' => '']);
            }
        }
        Schema::table('inventory_items', function (Blueprint $t) {
            $t->unique(['character_id', 'item_id', 'plus', 'pet_level', 'pet_xp'], 'inventory_copy_unique');
        });
        Schema::table('inventory_items', fn (Blueprint $t) => $t->dropUnique('inventory_copy_suffix_unique'));
        foreach (self::TABLES as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('suffix'));
        }
    }
};
