<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every admin action, so there is a record of who healed, killed or gifted what.
        Schema::create('admin_actions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('admin_id')->nullable()->constrained('users')->nullOnDelete(); // null: run from the server console
            $t->foreignId('target_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('action', 20);
            $t->json('details')->nullable();
            $t->timestamps();
            $t->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_actions');
    }
};
