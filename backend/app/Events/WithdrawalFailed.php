<?php

namespace App\Events;

use App\Models\CreatorWithdrawalRequest;

class WithdrawalFailed extends AbstractWithdrawalEvent
{
    public function __construct(CreatorWithdrawalRequest $withdrawal)
    {
        parent::__construct(
            withdrawal: $withdrawal,
            occurredAt: $withdrawal->failed_at?->toISOString() ?? now()->toISOString()
        );
    }

    public function broadcastAs(): string
    {
        return 'withdrawal.failed';
    }
}
