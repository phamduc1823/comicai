<?php

namespace App\Services\Contracts;

use App\Models\CoinTransaction;
use App\Models\CreatorWithdrawableLedger;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface WalletServiceInterface
{
    /**
     * Retrieve or lazily create a wallet for the user, granting welcome bonus if eligible.
     */
    public function getOrCreateWallet(User $user): Wallet;

    /**
     * Get the current coin balance of the user.
     */
    public function getBalance(User $user): int;

    /**
     * Grant welcome bonus to a newly registered user (strictly once).
     */
    public function grantWelcomeBonus(User $user): ?CoinTransaction;

    /**
     * Claim demo coins from faucet (enforces daily limit and feature flag).
     *
     * @deprecated Daily faucet free coins have been removed. Always throws FaucetDisabledException.
     * @return array{credited_amount: int, new_balance: int, faucet_remaining_today: int}
     */
    public function claimFaucet(User $user): array;

    /**
     * Get the remaining faucet claims available for today.
     *
     * @deprecated Daily faucet free coins have been removed. Always returns 0.
     */
    public function getRemainingFaucetCount(User $user): int;

    /**
     * Get welcome bonus configuration.
     *
     * @return array{enabled: bool, amount: int, updated_at: ?string}
     */
    public function getWelcomeBonusConfig(): array;

    /**
     * Update welcome bonus configuration.
     *
     * @return array{enabled: bool, amount: int, updated_at: ?string}
     */
    public function updateWelcomeBonusConfig(bool $enabled, int $amount, ?User $admin = null): array;

    /**
     * Get available coin top-up packages.
     *
     * @return array<string, mixed>
     */
    public function getTopUpPackages(): array;

    /**
     * Get paginated transaction history ledger for the user.
     */
    public function getTransactions(User $user, int $perPage = 15, ?string $type = null): LengthAwarePaginator;

    /**
     * Credit coins to user wallet for a confirmed bank transfer top-up order.
     */
    public function creditTopUp(User $user, \App\Models\CoinPaymentOrder $order, ?User $admin = null): CoinTransaction;

    /**
     * Admin manual refund for a chapter unlock transaction with VIP revocation.
     *
     * @return array<string, mixed>
     */
    public function refund(int $originalTransactionId, string $reason, ?string $idempotencyKey = null, ?User $admin = null): array;

    /**
     * Calculate how many coins of a spending debit must be drawn from withdrawable_balance
     * according to the Consumption Waterfall rule (non-withdrawable coins spent first).
     */
    public function calculateSpendingWithdrawableDebit(Wallet $wallet, int $spendAmount): int;

    /**
     * Record a spending_debit entry in creator_withdrawable_ledgers.
     */
    public function recordSpendingWithdrawableDebit(
        Wallet $wallet,
        int $withdrawableBefore,
        int $withdrawableDebit,
        CoinTransaction $tx,
        string $description,
        ?string $idempotencyKey = null
    ): ?CreatorWithdrawableLedger;

    /**
     * Record an earning_credit entry in creator_withdrawable_ledgers after debt recovery.
     */
    public function recordCreatorEarningWithdrawable(
        Wallet $wallet,
        int $withdrawableBefore,
        int $netCreatorAmount,
        CoinTransaction $creatorTx,
        int $purchaseId,
        string $comicTitle,
        ?string $idempotencyKey = null
    ): ?CreatorWithdrawableLedger;

    /**
     * Record a clawback_debit entry in creator_withdrawable_ledgers.
     */
    public function recordCreatorClawbackWithdrawable(
        Wallet $wallet,
        int $withdrawableBefore,
        int $withdrawableDebit,
        ?CoinTransaction $creatorTx,
        int $purchaseId,
        string $comicTitle,
        ?string $idempotencyKey = null
    ): ?CreatorWithdrawableLedger;

    /**
     * Calculate how many withdrawable coins may be restored for a refunded spending transaction.
     */
    public function calculateRestorableWithdrawable(int $originalTxId, int $refundAmount): int;

    /**
     * Record a refund_restore entry in creator_withdrawable_ledgers.
     */
    public function recordRefundRestoreWithdrawable(
        Wallet $wallet,
        int $withdrawableBefore,
        int $restoreAmount,
        int $originalTxId,
        CoinTransaction $refundTx
    ): ?CreatorWithdrawableLedger;
}
