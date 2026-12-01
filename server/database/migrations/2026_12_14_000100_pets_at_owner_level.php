<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pets' stats now come from their rarity and their own level, so every
 * existing pet is brought up to its owner's level (nobody's pet gets weaker).
 * Bag stacks of the same pet merge once they share a level.
 */
return new class extends Migration
{
    public function up(): void
    {
        $pets = DB::table('items')->where('slot', 4)->pluck('id');
        $levels = DB::table('characters')->pluck('level', 'id');

        DB::transaction(function () use ($pets, $levels) {
            // Bags: regroup each owner's copies of a pet by + level at the owner's level.
            $rows = DB::table('inventory_items')->whereIn('item_id', $pets)->get();
            $merged = [];
            foreach ($rows as $r) {
                $k = "{$r->character_id}:{$r->item_id}:{$r->plus}";
                $merged[$k] ??= ['character_id' => $r->character_id, 'item_id' => $r->item_id, 'plus' => $r->plus, 'quantity' => 0, 'bound_quantity' => 0, 'created_at' => $r->created_at, 'updated_at' => now()];
                $merged[$k]['quantity'] += $r->quantity;
                $merged[$k]['bound_quantity'] += $r->bound_quantity;
            }
            DB::table('inventory_items')->whereIn('id', $rows->pluck('id'))->delete();
            foreach ($merged as $m) {
                DB::table('inventory_items')->insert($m + ['pet_level' => max(1, (int) ($levels[$m['character_id']] ?? 1)), 'pet_xp' => 0]);
            }

            foreach (DB::table('equipped_items')->whereIn('item_id', $pets)->get() as $e) {
                DB::table('equipped_items')->where('id', $e->id)->update(['pet_level' => max(1, (int) ($levels[$e->character_id] ?? 1)), 'pet_xp' => 0]);
            }
            foreach (DB::table('pet_missions')->where('status', 'away')->get() as $m) {
                DB::table('pet_missions')->where('id', $m->id)->update(['pet_level' => max(1, (int) ($levels[$m->character_id] ?? 1)), 'pet_xp' => 0]);
            }
            foreach (DB::table('auctions')->where('status', 'open')->whereIn('item_id', $pets)->get() as $a) {
                DB::table('auctions')->where('id', $a->id)->update(['pet_level' => max(1, (int) ($levels[$a->seller_id] ?? 1)), 'pet_xp' => 0]);
            }
            // Pending trades: the sender's escrowed side is at the sender's level, what they ask for at the recipient's.
            foreach (DB::table('trade_offer_items')->join('trade_offers', 'trade_offers.id', '=', 'trade_offer_items.trade_offer_id')
                ->where('trade_offers.status', 'pending')->whereIn('trade_offer_items.item_id', $pets)
                ->get(['trade_offer_items.id', 'trade_offer_items.side', 'trade_offers.from_id', 'trade_offers.to_id']) as $l) {
                $owner = $l->side === 'give' ? $l->from_id : $l->to_id;
                DB::table('trade_offer_items')->where('id', $l->id)->update(['pet_level' => max(1, (int) ($levels[$owner] ?? 1)), 'pet_xp' => 0]);
            }
        });
    }

    public function down(): void
    {
        // Levels are kept; the old fixed stats come back with the old code.
    }
};
