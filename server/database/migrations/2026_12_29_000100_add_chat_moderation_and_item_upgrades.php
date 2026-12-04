<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('muted_until')->nullable();
            $table->string('mute_reason', 200)->nullable();
        });

        Schema::table('chat_messages', function (Blueprint $table) {
            $table->timestamp('hidden_at')->nullable()->index();
            $table->foreignId('hidden_by')->nullable()->constrained('users')->nullOnDelete();
        });

        // Gold a character has spent upgrading an item, and the highest milestone announced for it.
        Schema::create('item_upgrades', function (Blueprint $table) {
            $table->id();
            $table->foreignId('character_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('gold_spent')->default(0);
            $table->unsignedTinyInteger('announced_plus')->default(0);
            $table->timestamps();
            $table->unique(['character_id', 'item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('item_upgrades');
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('hidden_by');
            $table->dropIndex(['hidden_at']);
            $table->dropColumn('hidden_at');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['muted_until', 'mute_reason']);
        });
    }
};
