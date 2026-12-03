<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// An attack waits a few seconds so its victim can counter it; the fight is
// settled when the window closes (or straight away when they counter).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pending_attacks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('attacker_id')->constrained('characters')->cascadeOnDelete();
            $t->foreignId('defender_id')->constrained('characters')->cascadeOnDelete();
            $t->timestamp('resolves_at');
            $t->boolean('shield_dropped')->default(false);
            $t->timestamp('countered_at')->nullable();
            $t->foreignId('attack_log_id')->nullable()->constrained('attack_logs')->nullOnDelete();
            // The fight as the attacker saw it, for whoever asks after it's settled.
            $t->json('result')->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index(['resolved_at', 'resolves_at']);
            $t->index(['defender_id', 'resolved_at']);
            $t->index(['attacker_id', 'resolved_at']);
        });
        Schema::table('attack_logs', function (Blueprint $t) {
            $t->boolean('countered')->default(false);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pending_attacks');
        Schema::table('attack_logs', fn (Blueprint $t) => $t->dropColumn('countered'));
    }
};
