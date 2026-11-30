<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('items', function (Blueprint $t) {
            $t->id();
            $t->string('key', 40)->nullable()->unique();
            $t->string('name', 80)->unique();
            $t->unsignedTinyInteger('rarity')->index();
            $t->unsignedTinyInteger('slot')->index();
            $t->unsignedSmallInteger('level_req')->default(1);
            $t->integer('atk')->default(0);
            $t->integer('def')->default(0);
            $t->integer('hp')->default(0);
            $t->unsignedTinyInteger('use_action')->default(1);
            $t->json('effects')->nullable();
            $t->string('description', 255)->nullable();
            $t->string('source', 10)->default('drop')->index(); // drop, crate, shop, none
            $t->unsignedTinyInteger('crate_tier')->nullable();
            $t->timestamps();
        });

        Schema::create('enemies', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80)->unique();
            $t->unsignedSmallInteger('level')->index();
            $t->unsignedTinyInteger('rarity');
            $t->string('zone', 60);
            $t->unsignedInteger('hp');
            $t->unsignedInteger('atk');
            $t->unsignedInteger('def');
            $t->unsignedInteger('bonus_xp')->default(0);
            $t->boolean('is_boss')->default(false)->index();
            $t->timestamps();
        });

        Schema::create('characters', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('level')->default(1)->index();
            $t->unsignedBigInteger('exp')->default(0);
            $t->unsignedInteger('hp')->default(100);
            $t->unsignedInteger('max_hp')->default(100);
            $t->unsignedInteger('energy')->default(100);
            $t->unsignedInteger('max_energy')->default(100);
            $t->unsignedInteger('atk')->default(1);
            $t->unsignedInteger('def')->default(1);
            $t->unsignedBigInteger('silver')->default(100);
            $t->unsignedBigInteger('gold')->default(0);
            $t->unsignedBigInteger('dust')->default(0);
            $t->integer('rating')->default(500)->index();
            $t->unsignedSmallInteger('crate_pity')->default(0);
            $t->timestamp('shield_until')->nullable();
            $t->timestamp('regen_at')->nullable();
            $t->date('daily_claimed_on')->nullable();
            $t->timestamp('last_seen_at')->nullable()->index();
            $t->timestamps();
        });

        Schema::create('inventory_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('character_id')->constrained()->cascadeOnDelete();
            $t->foreignId('item_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('quantity');
            // How many of these are bound to the character (starter pack): usable, never tradeable.
            $t->unsignedInteger('bound_quantity')->default(0);
            $t->timestamps();
            $t->unique(['character_id', 'item_id']);
        });

        Schema::create('equipped_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('character_id')->constrained()->cascadeOnDelete();
            $t->unsignedTinyInteger('slot');
            $t->foreignId('item_id')->constrained();
            $t->timestamps();
            $t->unique(['character_id', 'slot']);
        });

        Schema::create('auctions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('seller_id')->constrained('characters')->cascadeOnDelete();
            $t->foreignId('item_id')->constrained();
            $t->unsignedInteger('quantity');
            $t->unsignedBigInteger('starting_bid');
            $t->unsignedBigInteger('current_bid')->nullable();
            $t->unsignedBigInteger('buyout');
            $t->foreignId('high_bidder_id')->nullable()->constrained('characters')->nullOnDelete();
            $t->string('status', 10)->default('open')->index(); // open, sold, expired, cancelled
            $t->timestamp('ends_at')->index();
            $t->timestamp('closed_at')->nullable();
            $t->timestamps();
        });

        Schema::create('attack_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('attacker_id')->constrained('characters')->cascadeOnDelete();
            $t->foreignId('defender_id')->constrained('characters')->cascadeOnDelete();
            $t->foreignId('winner_id')->nullable()->constrained('characters')->nullOnDelete();
            $t->unsignedInteger('attacker_damage_taken');
            $t->unsignedInteger('defender_damage_taken');
            $t->unsignedBigInteger('silver');
            $t->integer('rating_change')->default(0);
            $t->timestamp('created_at')->useCurrent()->index();
        });

        Schema::create('raids', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 10)->default('world'); // world, daily, weekly
            $t->timestamp('scheduled_for')->nullable();
            $t->foreignId('enemy_id')->constrained('enemies');
            $t->unsignedBigInteger('max_hp');
            $t->unsignedBigInteger('hp');
            $t->string('status', 10)->default('active'); // active, slain, expired
            $t->timestamp('starts_at');
            $t->timestamp('ends_at');
            $t->timestamp('ended_at')->nullable();
            $t->timestamps();
            $t->unique(['kind', 'scheduled_for']);
            $t->index(['kind', 'status']);
        });

        Schema::create('raid_participants', function (Blueprint $t) {
            $t->foreignId('raid_id')->constrained()->cascadeOnDelete();
            $t->foreignId('character_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('damage')->default(0);
            $t->unsignedInteger('hits')->default(0);
            $t->timestamps();
            $t->primary(['raid_id', 'character_id']);
        });

        Schema::create('chat_messages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sender_id')->nullable()->constrained('users')->cascadeOnDelete(); // null = system
            $t->foreignId('recipient_id')->nullable()->constrained('users')->cascadeOnDelete(); // null = world
            $t->string('body', 300);
            $t->timestamp('created_at')->useCurrent()->index();
            $t->index(['recipient_id', 'id']);
            $t->index(['sender_id', 'id']);
        });

        Schema::create('crate_openings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('character_id')->constrained()->cascadeOnDelete();
            $t->foreignId('crate_item_id')->constrained('items');
            $t->foreignId('item_id')->constrained('items');
            $t->unsignedTinyInteger('rarity')->index();
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('gold_orders', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('package', 20);
            $t->unsignedInteger('gold');
            $t->unsignedInteger('amount');
            $t->string('currency', 3);
            $t->string('provider', 20)->default('stripe');
            $t->string('provider_ref')->nullable()->index();
            $t->string('status', 10)->default('pending');
            $t->timestamp('paid_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['gold_orders', 'crate_openings', 'chat_messages', 'raid_participants', 'raids', 'attack_logs', 'auctions', 'equipped_items', 'inventory_items', 'characters', 'enemies', 'items'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
