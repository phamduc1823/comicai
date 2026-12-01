<?php

namespace App\Events;

use App\Models\CreatorWithdrawalRequest;

class WithdrawalCancelled extends AbstractWithdrawalEvent
{
    public function __construct(CreatorWithdrawalRequest $withdrawal)
    {
        parent::__construct(
            withdrawal: $withdrawal,
            occurredAt: $withdrawal->cancelled_at?->toISOString() ?? now()->toISOString()
        );
    }

    public function broadcastAs(): string
    {
        return 'withdrawal.cancelled';
    }
}
