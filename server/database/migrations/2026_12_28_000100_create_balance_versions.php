<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Balance settings edited in the admin panel: overrides on top of config/game.php.
// One draft at a time; the newest published version is live.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('balance_versions', function (Blueprint $t) {
            $t->id();
            $t->string('status', 10)->index();
            $t->json('overrides');
            $t->string('note')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('balance_versions');
    }
};
