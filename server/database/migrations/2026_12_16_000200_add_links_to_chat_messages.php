<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Items (with their upgrade and pet level), creatures and players a game message mentions. */
    public function up(): void
    {
        Schema::table('chat_messages', function (Blueprint $t) {
            $t->json('links')->nullable()->after('about_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('chat_messages', fn (Blueprint $t) => $t->dropColumn('links'));
    }
};
