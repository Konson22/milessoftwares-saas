<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Nothing to seed globally: each workspace is set up when the platform
 * provisions it (App\Platform\SetUpWorkspace), and demonstration data is
 * added per workspace with `php artisan booking:demo-data {workspace}`.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void {}
}
