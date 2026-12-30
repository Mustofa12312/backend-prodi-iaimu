<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /** Data demo dijalankan terpisah: php artisan db:seed --class=DemoSeeder */
    public function run(): void
    {
        $this->call(FoundationSeeder::class);
    }
}
