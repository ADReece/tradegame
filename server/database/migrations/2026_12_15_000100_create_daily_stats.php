<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What each character gained each day (UTC), for the daily leaderboard. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_stats', function (Blueprint $t) {
            $t->id();
            $t->foreignId('character_id')->constrained()->cascadeOnDelete();
            $t->date('day');
            $t->unsignedBigInteger('xp')->default(0);
            $t->integer('rating')->default(0);
            $t->timestamps();
            $t->unique(['character_id', 'day']);
            $t->index(['day', 'xp']);
            $t->index(['day', 'rating']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_stats');
    }
};
