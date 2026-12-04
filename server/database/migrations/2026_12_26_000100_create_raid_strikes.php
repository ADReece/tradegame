<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Every strike on a raid or world boss, for the live log everyone in the fight sees.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('raid_strikes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('raid_id')->constrained()->cascadeOnDelete();
            $t->foreignId('character_id')->constrained()->cascadeOnDelete();
            $t->foreignId('enemy_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedInteger('damage');
            $t->unsignedTinyInteger('crits')->default(0);
            $t->unsignedInteger('taken')->default(0);
            $t->boolean('dodged')->default(false);
            $t->boolean('felled')->default(false);
            $t->timestamp('created_at')->useCurrent();
            $t->index(['raid_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('raid_strikes');
    }
};
