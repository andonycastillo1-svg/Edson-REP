<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // La primera cuenta requiere un paso explícito con secretos externos.
        $this->call(RolesSeeder::class);
    }
}
