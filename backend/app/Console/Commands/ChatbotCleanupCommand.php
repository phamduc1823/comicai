<?php

namespace App\Console\Commands;

use App\Services\Chatbot\ChatbotMessageService;
use Illuminate\Console\Command;

class ChatbotCleanupCommand extends Command
{
    protected $signature = 'chatbot:cleanup';

    protected $description = 'Delete chatbot history from previous days and refund stale chat requests';

    public function handle(ChatbotMessageService $chat): int
    {
        $released = $chat->releaseStale();
        $deleted = $chat->purgeOldMessages();
        $this->info("Released {$released} stale request(s), deleted {$deleted} old message(s).");

        return self::SUCCESS;
    }
}
