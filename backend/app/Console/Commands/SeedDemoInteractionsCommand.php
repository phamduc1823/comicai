<?php

namespace App\Console\Commands;

use App\Services\DemoData\DemoInteractionService;
use Illuminate\Console\Command;

class SeedDemoInteractionsCommand extends Command
{
    protected $signature = 'demo:seed-interactions
                            {--dry-run : Preview changes without writing to database}
                            {--cleanup : Remove only records created by demo seeding manifest}';

    protected $description = 'Safely seed or cleanup demo interactions (views, ratings, comments, community posts & likes)';

    public function handle(DemoInteractionService $service): int
    {
        if (app()->environment('production')) {
            $this->error('Forbidden in production environment.');
            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        if ($this->option('cleanup')) {
            $result = $service->cleanup($dryRun);
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            if (! empty($result['aborted'])) {
                $this->error('Cleanup aborted because real user interactions exist on seeded posts/comments.');
                return self::FAILURE;
            }
            return self::SUCCESS;
        }

        $result = $service->seed($dryRun);
        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
