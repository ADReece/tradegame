<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Announcements can link an item (hover for its stats) and the player they're about.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_messages', function (Blueprint $t) {
            $t->foreignId('item_id')->nullable()->constrained('items')->nullOnDelete();
            $t->foreignId('about_user_id')->nullable()->constrained('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('chat_messages', function (Blueprint $t) {
            $t->dropConstrainedForeignId('item_id');
            $t->dropConstrainedForeignId('about_user_id');
        });
    }
};
