<?php

use Database\Seeders\ContentSeeder;
use Illuminate\Database\Migrations\Migration;

/** Crates are no longer sold in the shop: refresh content so the Gilded Cache description says so. */
return new class extends Migration
{
    public function up(): void
    {
        (new ContentSeeder)->run();
    }
};
