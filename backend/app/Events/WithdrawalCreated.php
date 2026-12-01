<?php

namespace App\Events;

use App\Models\CreatorWithdrawalRequest;

class WithdrawalCreated extends AbstractWithdrawalEvent
{
    public function __construct(CreatorWithdrawalRequest $withdrawal)
    {
        parent::__construct(
            withdrawal: $withdrawal,
            occurredAt: $withdrawal->created_at?->toISOString() ?? now()->toISOString()
        );
    }

    public function broadcastAs(): string
    {
        return 'withdrawal.created';
    }
}
