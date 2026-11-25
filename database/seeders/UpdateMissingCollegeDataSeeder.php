<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;

class UpdateMissingCollegeDataSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $this->command->info('Updating missing colleges, cutoffs, state assignments, and spelling fixes...');
        Artisan::call('import:missing-data', [], $this->command->getOutput());
        $this->command->info('UpdateMissingCollegeDataSeeder completed successfully.');
    }
}
