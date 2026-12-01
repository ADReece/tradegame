<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Encounters: an enemy found while hunting, with health that lasts between
 * fights so others can join in. Parties: small groups that share experience.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parties', function (Blueprint $table) {
            $table->id();
            $table->foreignId('leader_id')->constrained('characters')->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::create('party_invites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('party_id')->constrained()->cascadeOnDelete();
            $table->foreignId('character_id')->constrained()->cascadeOnDelete();
            $table->foreignId('inviter_id')->constrained('characters')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['party_id', 'character_id']);
        });

        Schema::create('encounters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('enemy_id')->constrained()->cascadeOnDelete();
            $table->foreignId('finder_id')->constrained('characters')->cascadeOnDelete();
            $table->unsignedInteger('hp');
            $table->unsignedInteger('max_hp');
            // active, won, gone (everyone left or it expired)
            $table->string('status', 10)->default('active')->index();
            // Anyone can join once the finder calls for help; before that only party members.
            $table->boolean('is_public')->default(false);
            $table->foreignId('killer_id')->nullable()->constrained('characters')->nullOnDelete();
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });

        Schema::create('encounter_fighters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('encounter_id')->constrained()->cascadeOnDelete();
            $table->foreignId('character_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('damage')->default(0);
            $table->unsignedSmallInteger('bouts')->default(0);
            $table->timestamp('left_at')->nullable();
            $table->timestamps();
            $table->unique(['encounter_id', 'character_id']);
        });

        Schema::table('characters', function (Blueprint $table) {
            $table->foreignId('encounter_id')->nullable()->after('shield_until')->constrained()->nullOnDelete();
            $table->foreignId('party_id')->nullable()->after('encounter_id')->constrained()->nullOnDelete();
            $table->timestamp('party_joined_at')->nullable()->after('party_id');
        });

        // Carry over enemies players had found but not yet fought.
        $rows = DB::table('characters')->join('enemies', 'enemies.id', '=', 'characters.hunt_enemy_id')
            ->whereNotNull('characters.hunt_enemy_id')->get(['characters.id', 'enemies.id as enemy_id', 'enemies.hp']);
        foreach ($rows as $r) {
            $id = DB::table('encounters')->insertGetId(['enemy_id' => $r->enemy_id, 'finder_id' => $r->id, 'hp' => $r->hp, 'max_hp' => $r->hp, 'status' => 'active', 'expires_at' => now()->addMinutes(30), 'created_at' => now(), 'updated_at' => now()]);
            DB::table('encounter_fighters')->insert(['encounter_id' => $id, 'character_id' => $r->id, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('characters')->where('id', $r->id)->update(['encounter_id' => $id]);
        }

        Schema::table('characters', function (Blueprint $table) {
            $table->dropConstrainedForeignId('hunt_enemy_id');
        });
    }

    public function down(): void
    {
        Schema::table('characters', function (Blueprint $table) {
            $table->foreignId('hunt_enemy_id')->nullable()->after('shield_until')->constrained('enemies')->nullOnDelete();
        });
        Schema::table('characters', function (Blueprint $table) {
            $table->dropConstrainedForeignId('encounter_id');
            $table->dropConstrainedForeignId('party_id');
            $table->dropColumn('party_joined_at');
        });
        Schema::dropIfExists('encounter_fighters');
        Schema::dropIfExists('encounters');
        Schema::dropIfExists('party_invites');
        Schema::dropIfExists('parties');
    }
};
