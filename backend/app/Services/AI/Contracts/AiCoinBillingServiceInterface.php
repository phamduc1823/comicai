<?php

namespace App\Services\AI\Contracts;

use App\Models\CoinTransaction;
use App\Models\User;

interface AiCoinBillingServiceInterface
{
    /**
     * Retrieve the server-approved Coin price for an AI feature, or null if not configured/approved.
     */
    public function getApprovedPrice(string $feature): ?int;

    /**
     * Check whether the user has enough Coins for the server-approved AI feature price.
     */
    public function hasSufficientCoins(User $user, string $feature): bool;

    /**
     * Atomically debit Coins for an AI task using WalletService Consumption Waterfall and idempotency.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function charge(User $user, string $feature, string $idempotencyKey, array $context = []): array;

    /**
     * Idempotently refund a prior AI Coin debit when the upstream AI operation fails.
     */
    public function refundOnFailure(User $user, CoinTransaction $debitTransaction, string $reason, string $idempotencyKey): CoinTransaction;
}
