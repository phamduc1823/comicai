<?php

namespace App\Services\Contracts;

use App\Models\CreatorBankAccount;
use App\Models\CreatorWithdrawalRequest;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;

interface CreatorWithdrawalServiceInterface
{
    /**
     * Get creator withdrawable balance summary and withdrawal constraints.
     *
     * @return array<string, mixed>
     */
    public function getWithdrawableBalance(User $creator): array;

    /**
     * List creator bank accounts (masked account numbers only).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listBankAccounts(User $creator): array;

    /**
     * Get single bank account detail owned by creator (includes decrypted account number).
     *
     * @return array<string, mixed>
     */
    public function getBankAccountDetail(User $creator, int $accountId): array;

    /**
     * Create a new encrypted bank account for creator.
     */
    public function createBankAccount(User $creator, array $data, ?UploadedFile $qrImage = null): CreatorBankAccount;

    /**
     * Update an existing bank account owned by creator (never alters past withdrawal snapshots).
     */
    public function updateBankAccount(
        User $creator,
        int $accountId,
        array $data,
        ?UploadedFile $qrImage = null,
        bool $removeQr = false
    ): CreatorBankAccount;

    /**
     * Set a bank account as the creator's single default account.
     */
    public function setDefaultBankAccount(User $creator, int $accountId): CreatorBankAccount;

    /**
     * Delete a bank account owned by creator (preserves withdrawal request snapshots).
     */
    public function deleteBankAccount(User $creator, int $accountId): void;

    /**
     * Resolve private storage path for bank account QR image owned by creator.
     */
    public function getBankAccountQrPath(User $creator, int $accountId): string;

    /**
     * Create a creator withdrawal request with atomic balance hold and bank snapshot.
     */
    public function createWithdrawalRequest(
        User $creator,
        array $data,
        ?string $idempotencyKey = null
    ): CreatorWithdrawalRequest;

    /**
     * List creator's own withdrawal requests (paginated, masked bank info).
     */
    public function listWithdrawalRequests(User $creator, array $filters = [], int $perPage = 15): LengthAwarePaginator;

    /**
     * Get detailed creator withdrawal request with status timeline and decrypted snapshot.
     *
     * @return array<string, mixed>
     */
    public function getWithdrawalRequestDetail(User $creator, int $requestId): array;

    /**
     * Cancel a pending withdrawal request owned by creator and refund held coins.
     */
    public function cancelWithdrawalRequest(User $creator, int $requestId, ?string $reason = null): CreatorWithdrawalRequest;

    /**
     * Resolve private storage path for withdrawal snapshot QR image owned by creator.
     */
    public function getWithdrawalQrPath(User $creator, int $requestId): string;

    /**
     * Admin: list all withdrawal requests with filtering, search, pagination and status stats.
     *
     * @return array{paginator: LengthAwarePaginator, stats: array<string, int>}
     */
    public function listAdminWithdrawals(User $admin, array $filters = [], int $perPage = 20): array;

    /**
     * Admin: get withdrawal request detail (bank account remains masked by default).
     *
     * @return array<string, mixed>
     */
    public function getAdminWithdrawalDetail(User $admin, int $requestId): array;

    /**
     * Admin: explicitly reveal decrypted bank account number with sensitive access audit trail.
     *
     * @return array<string, mixed>
     */
    public function revealAdminBankAccountNumber(
        User $admin,
        int $requestId,
        string $reason,
        ?string $ipAddress = null,
        ?string $userAgent = null
    ): array;

    /**
     * Admin: resolve private storage path for withdrawal snapshot QR image.
     */
    public function getAdminWithdrawalQrPath(User $admin, int $requestId): string;

    /**
     * Admin: transition withdrawal request pending -> processing without altering balances.
     */
    public function startProcessing(User $admin, int $requestId, ?string $idempotencyKey = null): CreatorWithdrawalRequest;

    /**
     * Admin: confirm bank transfer succeeded (processing -> paid) without deducting coins again.
     */
    public function confirmPaid(
        User $admin,
        int $requestId,
        ?string $bankTransactionReference = null,
        ?string $note = null,
        ?string $idempotencyKey = null
    ): CreatorWithdrawalRequest;

    /**
     * Admin: reject a pending withdrawal request (pending -> rejected) and refund held coins atomically.
     */
    public function rejectWithdrawal(
        User $admin,
        int $requestId,
        string $reason,
        ?string $idempotencyKey = null
    ): CreatorWithdrawalRequest;

    /**
     * Admin: mark a processing withdrawal as verified bank transfer failure (processing -> failed) and refund held coins.
     */
    public function markFailed(
        User $admin,
        int $requestId,
        string $reason,
        ?string $bankErrorCode = null,
        array $metadata = [],
        ?string $idempotencyKey = null
    ): CreatorWithdrawalRequest;

    /**
     * Admin: inspect wallet withdrawable reconciliation details and related ledgers.
     *
     * @return array<string, mixed>
     */
    public function getWalletReconciliationDetails(User $admin, int $walletId): array;

    /**
     * Admin: manually reconcile a flagged wallet's withdrawable balance with required evidence & ledger entry.
     *
     * @return array<string, mixed>
     */
    public function reconcileWalletWithdrawable(
        User $admin,
        int $walletId,
        int $targetWithdrawableBalance,
        string $reason,
        string $evidenceReference,
        ?string $idempotencyKey = null
    ): array;
}
