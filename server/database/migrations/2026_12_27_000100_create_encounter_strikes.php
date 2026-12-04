<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Every bout in a hunt encounter, for the live log everyone in the fight sees.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('encounter_strikes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('encounter_id')->constrained()->cascadeOnDelete();
            $t->foreignId('character_id')->constrained()->cascadeOnDelete();
            $t->string('outcome', 8);
            $t->unsignedTinyInteger('rounds');
            $t->unsignedInteger('damage');
            $t->unsignedInteger('taken')->default(0);
            $t->json('allies')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['encounter_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('encounter_strikes');
    }
};
