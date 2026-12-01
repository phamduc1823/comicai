<?php

namespace App\Events;

use App\Models\CreatorWithdrawalRequest;

class WithdrawalProcessing extends AbstractWithdrawalEvent
{
    public function __construct(CreatorWithdrawalRequest $withdrawal)
    {
        parent::__construct(
            withdrawal: $withdrawal,
            occurredAt: $withdrawal->processed_at?->toISOString() ?? now()->toISOString()
        );
    }

    public function broadcastAs(): string
    {
        return 'withdrawal.processing';
    }
}
