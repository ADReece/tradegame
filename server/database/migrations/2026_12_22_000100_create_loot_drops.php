<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Rare and better gear that players loot from creatures, for the recent big
// pulls showcase alongside crate pulls.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loot_drops', function (Blueprint $t) {
            $t->id();
            $t->foreignId('character_id')->constrained()->cascadeOnDelete();
            $t->foreignId('enemy_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('item_id')->constrained('items');
            $t->unsignedTinyInteger('rarity')->index();
            $t->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loot_drops');
    }
};
