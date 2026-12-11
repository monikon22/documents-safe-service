<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     *
     * Staging fixtures never reach production data.
     */
    public function run(): void
    {
        if (! app()->environment('production')) {
            $this->call(StagingSeeder::class);
        }
    }
}
