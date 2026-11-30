<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /** Content (also loaded by the 2026_12_01_000200 migration). Bots: php artisan game:seed-bots 20 1 30 */
    public function run(): void
    {
        $this->call(ContentSeeder::class);
    }
}
