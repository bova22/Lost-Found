<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\GuardsDemoEnvironment;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use GuardsDemoEnvironment;

    public function run(): void
    {
        // Validate before even reference tables are touched; no default demo credentials.
        $this->assertDemoEnvironment();
        $this->demoPassword();
        $this->call(DemoDataSeeder::class);
    }
}
