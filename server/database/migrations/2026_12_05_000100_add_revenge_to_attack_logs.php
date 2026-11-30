<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// After being attacked, the defender has a short window to strike back with a revenge bonus.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attack_logs', function (Blueprint $t) {
            $t->timestamp('revenge_until')->nullable();
            $t->timestamp('revenged_at')->nullable();
            $t->foreignId('revenge_of_id')->nullable()->constrained('attack_logs')->nullOnDelete();
            $t->index(['defender_id', 'attacker_id', 'revenge_until']);
        });
    }

    public function down(): void
    {
        Schema::table('attack_logs', function (Blueprint $t) {
            $t->dropConstrainedForeignId('revenge_of_id');
            $t->dropIndex(['defender_id', 'attacker_id', 'revenge_until']);
            $t->dropColumn(['revenge_until', 'revenged_at']);
        });
    }
};
