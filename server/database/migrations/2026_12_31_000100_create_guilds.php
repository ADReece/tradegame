<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Guilds: lasting groups of players with their own chat, a shared bank and
 * storage, a tax on members' looted silver, and wars with other guilds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guilds', function (Blueprint $t) {
            $t->id();
            $t->string('name', 24)->unique();
            $t->string('tag', 4)->unique();
            $t->foreignId('leader_id')->constrained('characters')->cascadeOnDelete();
            $t->unsignedBigInteger('bank_silver')->default(0);
            $t->unsignedTinyInteger('tax_pct')->default(0);
            // Who may use storage and the bank: member, officer or leader (and everyone above).
            $t->string('deposit_rank', 10)->default('member');
            $t->string('withdraw_rank', 10)->default('officer');
            $t->string('bank_rank', 10)->default('leader');
            $t->timestamps();
        });

        Schema::table('characters', function (Blueprint $t) {
            $t->foreignId('guild_id')->nullable()->after('party_joined_at')->constrained()->nullOnDelete();
            $t->string('guild_rank', 10)->nullable()->after('guild_id');
            $t->timestamp('guild_joined_at')->nullable()->after('guild_rank');
            $t->unsignedBigInteger('guild_tax_paid')->default(0)->after('guild_joined_at');
        });

        Schema::create('guild_invites', function (Blueprint $t) {
            $t->id();
            $t->foreignId('guild_id')->constrained()->cascadeOnDelete();
            $t->foreignId('character_id')->constrained()->cascadeOnDelete();
            $t->foreignId('inviter_id')->constrained('characters')->cascadeOnDelete();
            $t->timestamps();
            $t->unique(['guild_id', 'character_id']);
        });

        Schema::create('guild_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('guild_id')->constrained()->cascadeOnDelete();
            $t->foreignId('item_id')->constrained()->cascadeOnDelete();
            $t->unsignedTinyInteger('plus')->default(0);
            $t->unsignedSmallInteger('pet_level')->default(1);
            $t->unsignedInteger('pet_xp')->default(0);
            $t->string('suffix', 32)->default('');
            $t->unsignedInteger('quantity');
            $t->timestamps();
            $t->index(['guild_id', 'item_id']);
        });

        // Storage and bank movements, for the guild's ledger.
        Schema::create('guild_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('guild_id')->constrained()->cascadeOnDelete();
            $t->foreignId('character_id')->nullable()->constrained()->nullOnDelete();
            $t->string('action', 20);
            $t->foreignId('item_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedTinyInteger('plus')->default(0);
            $t->string('suffix', 32)->default('');
            $t->unsignedInteger('quantity')->default(0);
            $t->unsignedBigInteger('silver')->default(0);
            $t->timestamp('created_at')->useCurrent();
            $t->index(['guild_id', 'id']);
        });

        Schema::create('guild_wars', function (Blueprint $t) {
            $t->id();
            $t->foreignId('attacker_id')->constrained('guilds')->cascadeOnDelete();
            $t->foreignId('defender_id')->constrained('guilds')->cascadeOnDelete();
            $t->unsignedInteger('attacker_wins')->default(0);
            $t->unsignedInteger('defender_wins')->default(0);
            // active, ended
            $t->string('status', 10)->default('active')->index();
            $t->foreignId('winner_id')->nullable()->constrained('guilds')->nullOnDelete();
            $t->boolean('surrendered')->default(false);
            $t->unsignedBigInteger('spoils')->default(0);
            $t->timestamp('ends_at')->index();
            $t->timestamps();
        });

        Schema::table('chat_messages', function (Blueprint $t) {
            $t->foreignId('guild_id')->nullable()->constrained()->cascadeOnDelete();
            $t->index(['guild_id', 'id']);
        });
    }

    public function down(): void
    {
        // Without the column they would read as world chat.
        DB::table('chat_messages')->whereNotNull('guild_id')->delete();
        Schema::table('chat_messages', function (Blueprint $t) {
            $t->dropIndex(['guild_id', 'id']);
            $t->dropConstrainedForeignId('guild_id');
        });
        Schema::table('characters', function (Blueprint $t) {
            $t->dropConstrainedForeignId('guild_id');
            $t->dropColumn(['guild_rank', 'guild_joined_at', 'guild_tax_paid']);
        });
        Schema::dropIfExists('guild_wars');
        Schema::dropIfExists('guild_logs');
        Schema::dropIfExists('guild_items');
        Schema::dropIfExists('guild_invites');
        Schema::dropIfExists('guilds');
    }
};
