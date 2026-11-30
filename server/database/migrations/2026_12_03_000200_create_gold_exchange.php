<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Player-run gold <-> silver exchange. Open orders hold their gold
        // (sell) or silver (buy) in escrow until filled or cancelled.
        Schema::create('exchange_orders', function (Blueprint $t) {
            $t->id();
            $t->foreignId('character_id')->constrained()->cascadeOnDelete();
            $t->string('side', 4);                      // buy | sell (gold)
            $t->unsignedInteger('price');               // silver per gold
            $t->unsignedInteger('quantity');            // gold
            $t->unsignedInteger('remaining');
            $t->string('status', 10)->default('open');  // open | filled | cancelled
            $t->timestamps();
            $t->index(['side', 'status', 'price']);
            $t->index(['character_id', 'status']);
        });

        Schema::create('exchange_fills', function (Blueprint $t) {
            $t->id();
            $t->foreignId('buy_order_id')->constrained('exchange_orders')->cascadeOnDelete();
            $t->foreignId('sell_order_id')->constrained('exchange_orders')->cascadeOnDelete();
            $t->unsignedInteger('quantity');
            $t->unsignedInteger('price');
            $t->unsignedBigInteger('fee');
            $t->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_fills');
        Schema::dropIfExists('exchange_orders');
    }
};
