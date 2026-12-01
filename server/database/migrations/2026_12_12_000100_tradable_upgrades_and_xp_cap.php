<?php

use App\Enums\Slot;
use Database\Seeders\ContentSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Upgraded pets and trinkets become tradable: auctions and trade lines carry
 * the + level, and existing upgraded pet/trinket copies are unbound. Content
 * is refreshed for the smaller experience bonuses.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('auctions', fn (Blueprint $t) => $t->unsignedTinyInteger('plus')->default(0)->after('item_id'));
        Schema::table('trade_offer_items', fn (Blueprint $t) => $t->unsignedTinyInteger('plus')->default(0)->after('item_id'));

        DB::table('inventory_items')->where('plus', '>', 0)
            ->whereIn('item_id', DB::table('items')->whereIn('slot', [Slot::Pet->value, Slot::Trinket->value])->select('id'))
            ->update(['bound_quantity' => 0]);

        (new ContentSeeder)->run();
    }

    public function down(): void
    {
        Schema::table('auctions', fn (Blueprint $t) => $t->dropColumn('plus'));
        Schema::table('trade_offer_items', fn (Blueprint $t) => $t->dropColumn('plus'));
    }
};
