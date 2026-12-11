<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Staging fixtures. Intentionally empty for now: the fixtures (documents and
 * their files) arrive together with the document schema. Seeders must stay
 * idempotent, the staging init service runs this one on every start.
 */
class StagingSeeder extends Seeder
{
    public function run(): void
    {
        //
    }
}
