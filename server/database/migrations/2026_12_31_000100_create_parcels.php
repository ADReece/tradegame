<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Silver and items waiting in a player's notifications to be collected (e.g. auction sales). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parcels', function (Blueprint $t) {
            $t->id();
            $t->foreignId('character_id')->constrained()->cascadeOnDelete();
            $t->foreignId('chat_message_id')->nullable()->unique()->constrained('chat_messages')->nullOnDelete();
            $t->unsignedBigInteger('silver')->default(0);
            $t->foreignId('item_id')->nullable()->constrained('items');
            $t->unsignedInteger('quantity')->default(0);
            $t->unsignedTinyInteger('plus')->default(0);
            $t->unsignedSmallInteger('pet_level')->default(1);
            $t->unsignedInteger('pet_xp')->default(0);
            $t->string('suffix', 32)->default('');
            $t->timestamp('collected_at')->nullable();
            $t->timestamps();
            $t->index(['character_id', 'collected_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('parcels');
    }
};
