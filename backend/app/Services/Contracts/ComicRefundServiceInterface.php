<?php

namespace App\Services\Contracts;

use App\Models\User;

interface ComicRefundServiceInterface
{
    /**
     * Process an admin refund for a VIP comic purchase.
     *
     * @param int|string $purchaseIdOrTxId
     * @param string $reason
     * @param User $admin
     * @param string|null $idempotencyKey
     * @return array<string, mixed>
     */
    public function refundPurchase(
        int|string $purchaseIdOrTxId,
        string $reason,
        User $admin,
        ?string $idempotencyKey = null,
        ?string $lookupBy = null
    ): array;
}
