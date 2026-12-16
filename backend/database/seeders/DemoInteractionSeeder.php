<?php

namespace Database\Seeders;

use App\Services\DemoData\DemoInteractionService;
use Illuminate\Database\Seeder;

class DemoInteractionSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            $this->command?->warn('DemoInteractionSeeder skipped in production.');
            return;
        }

        $summary = app(DemoInteractionService::class)->seed(false);
        $this->command?->info('DemoInteractionSeeder completed: ' . json_encode($summary));
    }
}
