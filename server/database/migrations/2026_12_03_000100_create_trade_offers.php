<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A direct trade between two players. The sender's side is held in
        // escrow from the moment the offer is made.
        Schema::create('trade_offers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('from_id')->constrained('characters')->cascadeOnDelete();
            $t->foreignId('to_id')->constrained('characters')->cascadeOnDelete();
            $t->unsignedBigInteger('give_silver')->default(0);
            $t->unsignedBigInteger('want_silver')->default(0);
            $t->string('note', 200)->nullable();
            $t->string('status', 10)->default('pending')->index(); // pending, accepted, declined, cancelled, expired
            $t->timestamp('expires_at')->index();
            $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
            $t->index(['to_id', 'status']);
            $t->index(['from_id', 'status']);
        });

        Schema::create('trade_offer_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('trade_offer_id')->constrained()->cascadeOnDelete();
            $t->foreignId('item_id')->constrained();
            $t->string('side', 4); // give (from sender), want (from recipient)
            $t->unsignedInteger('quantity');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trade_offer_items');
        Schema::dropIfExists('trade_offers');
    }
};
