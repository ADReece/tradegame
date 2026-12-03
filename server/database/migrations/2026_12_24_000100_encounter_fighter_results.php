<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What each fighter got when someone else landed the killing blow, so their screen can show it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('encounter_fighters', function (Blueprint $t) {
            $t->json('result')->nullable();
            $t->timestamp('seen_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('encounter_fighters', fn (Blueprint $t) => $t->dropColumn(['result', 'seen_at']));
    }
};
