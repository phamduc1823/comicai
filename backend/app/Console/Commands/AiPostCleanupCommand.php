<?php

namespace App\Console\Commands;

use App\Services\PostAssistant\PostAssistantService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class AiPostCleanupCommand extends Command
{
    protected $signature = 'ai-post:cleanup';

    protected $description = 'Refund stale post-writer requests and delete expired drafts';

    public function handle(PostAssistantService $assistant): int
    {
        if (! Schema::hasTable('ai_post_requests')) {
            return self::SUCCESS;
        }

        $released = $assistant->releaseStale();
        $purged = $assistant->purge();
        $this->info("Released {$released} stale request(s), removed {$purged} expired draft(s).");

        return self::SUCCESS;
    }
}
