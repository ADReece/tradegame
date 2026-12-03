<?php

use Database\Seeders\ContentSeeder;
use Illuminate\Database\Migrations\Migration;

/** Adds the thorns trinkets and pets (thorns_pct reflects part of each blow taken). */
return new class extends Migration
{
    public function up(): void
    {
        (new ContentSeeder)->run();
    }
};
