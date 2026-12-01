<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Health potions bought from the merchant today (UTC); the price climbs past set amounts.
        Schema::table('characters', function (Blueprint $t) {
            $t->unsignedInteger('merchant_potions_today')->default(0);
            $t->date('merchant_potions_on')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('characters', function (Blueprint $t) {
            $t->dropColumn(['merchant_potions_today', 'merchant_potions_on']);
        });
    }
};
