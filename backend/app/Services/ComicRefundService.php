<?php

namespace App\Services;

use App\Models\CoinTransaction;
use App\Models\Comic;
use App\Models\ComicPurchase;
use App\Models\ComicRefund;
use App\Models\ComicRevenueDistribution;
use App\Models\CreatorDebtLedger;
use App\Models\PlatformRevenueLedger;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Contracts\ComicRefundServiceInterface;
use App\Services\Contracts\WalletServiceInterface;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ComicRefundService implements ComicRefundServiceInterface
{
    public function __construct(
        protected WalletServiceInterface $walletService,
        protected NotificationService $notificationService
    ) {}

    /**
     * Process an admin refund for a VIP comic purchase.
     * Enforces atomic transaction, deterministic locking, creator revenue clawback,
     * creator debt ledger tracking, and after-commit notifications.
     */
    public function refundPurchase(
        int|string $purchaseIdOrTxId,
        string $reason,
        User $admin,
        ?string $idempotencyKey = null,
        ?string $lookupBy = null
    ): array {
        // 1. Admin permission check
        if ($admin->role !== 'admin') {
            abort(403, 'Chỉ quản trị viên mới có quyền thực hiện hoàn tiền.');
        }

        if (trim($reason) === '') {
            abort(422, 'Vui lòng cung cấp lý do hoàn tiền.');
        }

        // 2. Check Idempotency Key first
        if ($idempotencyKey) {
            $existingRefund = ComicRefund::with(['purchase', 'comic', 'reader', 'creator'])
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existingRefund) {
                return $this->formatRefundResult($existingRefund, true);
            }
        }

        // 3. Find target ComicPurchase without ambiguous OR between id and transaction_id
        $purchase = $this->resolveTargetPurchase($purchaseIdOrTxId, $lookupBy);

        if (! $purchase) {
            abort(404, 'Không tìm thấy giao dịch mua truyện VIP cần hoàn tiền.');
        }

        // 4. Verify purchase is eligible for refund
        if ($purchase->status !== 'active') {
            $existingRefund = ComicRefund::with(['purchase', 'comic', 'reader', 'creator'])
                ->where('purchase_id', $purchase->id)
                ->first();

            if ($existingRefund && $idempotencyKey && $existingRefund->idempotency_key === $idempotencyKey) {
                return $this->formatRefundResult($existingRefund, true);
            }

            abort(422, 'Giao dịch mua truyện này không ở trạng thái hoạt động hoặc đã được hoàn tiền trước đó.');
        }

        $comic = $purchase->comic ?? Comic::findOrFail($purchase->comic_id);
        $reader = $purchase->user ?? User::findOrFail($purchase->user_id);
        $creator = User::findOrFail($comic->user_id);

        $readerId = (int) $reader->id;
        $creatorId = (int) $creator->id;

        // 5. Run atomic database transaction with deterministic lock ordering
        $refundRecord = DB::transaction(function () use (
            $purchase,
            $comic,
            $reader,
            $creator,
            $readerId,
            $creatorId,
            $admin,
            $reason,
            $idempotencyKey
        ) {
            // Deterministic wallet locking order by user ID to prevent deadlocks
            $lockIds = [$readerId, $creatorId];
            sort($lockIds);

            $wallets = [];
            foreach ($lockIds as $uid) {
                $w = Wallet::where('user_id', $uid)->lockForUpdate()->first();
                if (! $w) {
                    $u = $uid === $readerId ? $reader : $creator;
                    $this->walletService->getOrCreateWallet($u);
                    $w = Wallet::where('user_id', $uid)->lockForUpdate()->firstOrFail();
                }
                $wallets[$uid] = $w;
            }

            $readerWallet = $wallets[$readerId];
            $creatorWallet = $wallets[$creatorId];

            // Re-verify purchase status under lock
            $lockedPurchase = ComicPurchase::where('id', $purchase->id)->lockForUpdate()->firstOrFail();
            if ($lockedPurchase->status !== 'active') {
                abort(422, 'Giao dịch mua truyện đã thay đổi trạng thái hoặc đã được hoàn tiền.');
            }

            $originalPurchaseTxId = $lockedPurchase->transaction_id ? (int) $lockedPurchase->transaction_id : null;
            if ($originalPurchaseTxId !== null && CoinTransaction::where('refund_for_transaction_id', $originalPurchaseTxId)->exists()) {
                abort(422, 'Giao dịch mua gốc này đã được hoàn tiền trước đó.');
            }

            // Find revenue distribution (prioritizing settled distribution from the latest purchase)
            $dist = ComicRevenueDistribution::where('purchase_id', $purchase->id)
                ->where('status', 'settled')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            $grossRefund = (int) $lockedPurchase->price_paid;

            if ($dist) {
                $creatorOriginalAmount = (int) $dist->creator_amount;
                $platformReversalAmount = (int) $dist->platform_amount;
            } else {
                // Fallback check: Look up historical Creator revenue transaction and debt ledger for this purchase
                $creatorRevTx = CoinTransaction::where('reference_type', ComicPurchase::class)
                    ->where('reference_id', $lockedPurchase->id)
                    ->where('type', 'creator_revenue')
                    ->where('user_id', $creatorId)
                    ->latest('id')
                    ->first();

                $debtRecoveredLedger = CreatorDebtLedger::where('reference_type', ComicPurchase::class)
                    ->where('reference_id', $lockedPurchase->id)
                    ->where('type', 'debt_recovered')
                    ->where('creator_id', $creatorId)
                    ->latest('id')
                    ->first();

                if ($creatorRevTx) {
                    $creatorOriginalAmount = (int) $creatorRevTx->amount + (int) ($debtRecoveredLedger?->amount ?? 0);
                    $platformReversalAmount = $grossRefund - $creatorOriginalAmount;
                } else {
                    $denominator = (int) config('vip.revenue_share.denominator', 10000);
                    if ($denominator <= 0) {
                        $denominator = 10000;
                    }
                    $rate = (int) config('vip.revenue_share.creator_share_rate', 7000);
                    $creatorOriginalAmount = intdiv($grossRefund * $rate, $denominator);
                    $platformReversalAmount = $grossRefund - $creatorOriginalAmount;
                }
            }

            // Financial integrity assertion: Original allocation must exactly equal price paid
            if ($creatorOriginalAmount + $platformReversalAmount !== $grossRefund || $platformReversalAmount < 0 || $creatorOriginalAmount < 0) {
                abort(500, 'Lỗi toàn vẹn tài chính: Tổng phân bổ tác giả và nền tảng không khớp với giá mua ban đầu.');
            }

            // Calculate Creator clawback and debt creation using integer math
            $creatorAvailableBalance = (int) $creatorWallet->balance;
            $creatorClawback = min($creatorOriginalAmount, $creatorAvailableBalance);
            $creatorDebtCreated = max(0, $creatorOriginalAmount - $creatorClawback);
            $creatorDebtBefore = (int) ($creatorWallet->debt_balance ?? 0);
            $creatorDebtAfter = $creatorDebtBefore + $creatorDebtCreated;

            // Step 1: Credit Reader Wallet (and restore only withdrawable coins actually spent in original tx)
            $readerBefore = (int) $readerWallet->balance;
            $readerAfter = $readerBefore + $grossRefund;
            $readerWithdrawableBefore = (int) ($readerWallet->withdrawable_balance ?? 0);
            $readerRestoreAmount = $originalPurchaseTxId !== null
                ? $this->walletService->calculateRestorableWithdrawable($originalPurchaseTxId, $grossRefund)
                : 0;
            $readerWithdrawableAfter = min($readerAfter, $readerWithdrawableBefore + $readerRestoreAmount);
            $actualReaderRestored = max(0, $readerWithdrawableAfter - $readerWithdrawableBefore);

            $readerWallet->balance = $readerAfter;
            $readerWallet->withdrawable_balance = $readerWithdrawableAfter;
            $readerWallet->save();

            // Record Reader CoinTransaction
            $readerTx = CoinTransaction::create([
                'wallet_id' => $readerWallet->id,
                'user_id' => $readerId,
                'type' => 'refund',
                'amount' => $grossRefund,
                'balance_before' => $readerBefore,
                'balance_after' => $readerAfter,
                'reference_type' => ComicPurchase::class,
                'reference_id' => $lockedPurchase->id,
                'refund_for_transaction_id' => $originalPurchaseTxId,
                'description' => "Hoàn tiền mua truyện VIP: {$comic->title}",
                'idempotency_key' => $idempotencyKey ? 'reader_refund_' . $idempotencyKey : null,
                'created_at' => now(),
            ]);

            if ($actualReaderRestored > 0 && $originalPurchaseTxId !== null) {
                $this->walletService->recordRefundRestoreWithdrawable(
                    wallet: $readerWallet,
                    withdrawableBefore: $readerWithdrawableBefore,
                    restoreAmount: $actualReaderRestored,
                    originalTxId: $originalPurchaseTxId,
                    refundTx: $readerTx
                );
            }

            // Step 2: Debit Creator Wallet (if clawback > 0)
            $creatorTx = null;
            $creatorWithdrawableBefore = (int) ($creatorWallet->withdrawable_balance ?? 0);
            $creatorWithdrawableAfter = $creatorWithdrawableBefore;
            if ($creatorClawback > 0) {
                $creatorBefore = (int) $creatorWallet->balance;
                $creatorAfter = $creatorBefore - $creatorClawback;
                $creatorWithdrawableAfter = max(
                    0,
                    min($creatorAfter, $creatorWithdrawableBefore - min($creatorWithdrawableBefore, $creatorClawback))
                );
                $creatorWallet->balance = $creatorAfter;
                $creatorWallet->withdrawable_balance = $creatorWithdrawableAfter;

                $creatorTx = CoinTransaction::create([
                    'wallet_id' => $creatorWallet->id,
                    'user_id' => $creatorId,
                    'type' => 'creator_clawback',
                    'amount' => $creatorClawback,
                    'balance_before' => $creatorBefore,
                    'balance_after' => $creatorAfter,
                    'reference_type' => ComicPurchase::class,
                    'reference_id' => $lockedPurchase->id,
                    'description' => "Thu hồi doanh thu truyện bị hoàn tiền: {$comic->title}",
                    'idempotency_key' => $idempotencyKey ? 'creator_clawback_' . $idempotencyKey : null,
                    'created_at' => now(),
                ]);
            }
            $creatorWithdrawableDebit = max(0, $creatorWithdrawableBefore - $creatorWithdrawableAfter);

            // Step 3: Record Creator Debt (if clawback shortfall > 0)
            if ($creatorDebtCreated > 0) {
                $creatorWallet->debt_balance = $creatorDebtAfter;
            }
            $creatorWallet->save();

            if ($creatorWithdrawableDebit > 0) {
                $this->walletService->recordCreatorClawbackWithdrawable(
                    wallet: $creatorWallet,
                    withdrawableBefore: $creatorWithdrawableBefore,
                    withdrawableDebit: $creatorWithdrawableDebit,
                    creatorTx: $creatorTx,
                    purchaseId: $lockedPurchase->id,
                    comicTitle: $comic->title,
                    idempotencyKey: $idempotencyKey
                );
            }

            // Step 4: Revoke ComicPurchase access
            $lockedPurchase->status = 'refunded';
            $lockedPurchase->revoked_at = now();
            $lockedPurchase->refund_transaction_id = $readerTx->id;
            $lockedPurchase->save();

            // Step 5: Mark revenue distribution refunded
            if ($dist) {
                $dist->status = 'refunded';
                $dist->save();
            }

            // Step 6: Create immutable ComicRefund audit record
            $refund = ComicRefund::create([
                'purchase_id' => $lockedPurchase->id,
                'comic_id' => $comic->id,
                'reader_id' => $readerId,
                'creator_id' => $creatorId,
                'admin_id' => (int) $admin->id,
                'gross_refund_amount' => $grossRefund,
                'creator_reversal_amount' => $creatorOriginalAmount,
                'creator_clawback_amount' => $creatorClawback,
                'creator_debt_created' => $creatorDebtCreated,
                'platform_reversal_amount' => $platformReversalAmount,
                'reason' => $reason,
                'status' => 'completed',
                'idempotency_key' => $idempotencyKey,
                'reader_transaction_id' => $readerTx->id,
                'creator_transaction_id' => $creatorTx?->id,
            ]);

            // Step 6.1: Record dedicated Platform Revenue Reversal Ledger entry
            $platformLedger = PlatformRevenueLedger::create([
                'transaction_type' => 'platform_reversal',
                'amount' => $platformReversalAmount,
                'purchase_id' => $lockedPurchase->id,
                'distribution_id' => $dist?->id,
                'refund_id' => $refund->id,
                'comic_id' => $comic->id,
                'reader_id' => $readerId,
                'creator_id' => $creatorId,
                'admin_id' => (int) $admin->id,
                'status' => 'completed',
                'idempotency_key' => $idempotencyKey ? 'platform_reversal_' . $idempotencyKey : null,
                'description' => "Đảo doanh thu nền tảng do hoàn tiền truyện VIP: {$comic->title}",
                'recorded_at' => now(),
            ]);

            // Step 7: Record Creator Debt Ledger entry linked to refund
            if ($creatorDebtCreated > 0) {
                CreatorDebtLedger::create([
                    'creator_id' => $creatorId,
                    'refund_id' => $refund->id,
                    'type' => 'debt_incurred',
                    'amount' => $creatorDebtCreated,
                    'debt_before' => $creatorDebtBefore,
                    'debt_after' => $creatorDebtAfter,
                    'reference_type' => ComicPurchase::class,
                    'reference_id' => $lockedPurchase->id,
                    'description' => "Ghi nhận nợ do số dư ví không đủ thu hồi hoàn tiền: {$comic->title}",
                    'created_at' => now(),
                ]);
            }

            // Step 8: After-commit notifications (only dispatch on committed transaction)
            DB::afterCommit(function () use (
                $reader,
                $creator,
                $comic,
                $admin,
                $grossRefund,
                $creatorClawback,
                $creatorDebtCreated,
                $reason,
                $readerTx,
                $refund
            ) {
                // Notify Reader
                try {
                    $this->notificationService->notifyWalletRefund(
                        recipient: $reader,
                        refundAmount: $grossRefund,
                        reason: $reason,
                        refundTxId: (int) $readerTx->id,
                        chapterId: null,
                        admin: $admin
                    );
                } catch (\Throwable $e) {
                    report($e);
                }

                // Notify Creator
                try {
                    $this->notificationService->notifyCreatorRevenueClawback(
                        creator: $creator,
                        comic: $comic,
                        clawbackAmount: $creatorClawback,
                        debtCreated: $creatorDebtCreated,
                        reason: $reason,
                        refundId: (int) $refund->id,
                        admin: $admin
                    );
                } catch (\Throwable $e) {
                    report($e);
                }
            });

            return $refund;
        });

        return $this->formatRefundResult($refundRecord, false);
    }

    /**
     * Resolve target ComicPurchase deterministically without ambiguous OR queries.
     */
    protected function resolveTargetPurchase(int|string $purchaseIdOrTxId, ?string $lookupBy = null): ?ComicPurchase
    {
        if ($lookupBy === 'purchase_id') {
            return ComicPurchase::with(['comic', 'user'])
                ->where('id', $purchaseIdOrTxId)
                ->first();
        }

        if ($lookupBy === 'transaction_id') {
            return $this->findPurchaseByTransactionId($purchaseIdOrTxId);
        }

        // Default direct service call: prefer exact primary key match first, then transaction_id
        $byId = ComicPurchase::with(['comic', 'user'])
            ->where('id', $purchaseIdOrTxId)
            ->first();

        if ($byId) {
            return $byId;
        }

        return $this->findPurchaseByTransactionId($purchaseIdOrTxId);
    }

    /**
     * Resolve ComicPurchase by its active or historical comic_purchase CoinTransaction ID.
     */
    protected function findPurchaseByTransactionId(int|string $txId): ?ComicPurchase
    {
        $byActiveTx = ComicPurchase::with(['comic', 'user'])
            ->where('transaction_id', $txId)
            ->first();

        if ($byActiveTx) {
            return $byActiveTx;
        }

        $tx = CoinTransaction::where('id', $txId)
            ->where('type', 'comic_purchase')
            ->first();

        if ($tx && $tx->reference_type === ComicPurchase::class && $tx->reference_id) {
            $purchase = ComicPurchase::with(['comic', 'user'])
                ->where('id', $tx->reference_id)
                ->first();

            if ($purchase && (int) $purchase->transaction_id !== (int) $txId && $purchase->status === 'active') {
                abort(422, 'Giao dịch mua gốc này đã được hoàn tiền trước đó.');
            }

            return $purchase;
        }

        return null;
    }

    /**
     * Format refund result into standardized API response structure.
     */
    protected function formatRefundResult(ComicRefund $refund, bool $isIdempotentReplay = false): array
    {
        return [
            'refund_id' => (int) $refund->id,
            'purchase_id' => (int) $refund->purchase_id,
            'comic_id' => (int) $refund->comic_id,
            'reader_id' => (int) $refund->reader_id,
            'creator_id' => (int) $refund->creator_id,
            'gross_refund_amount' => (int) $refund->gross_refund_amount,
            'creator_reversal_amount' => (int) $refund->creator_reversal_amount,
            'creator_clawback_amount' => (int) $refund->creator_clawback_amount,
            'creator_debt_created' => (int) $refund->creator_debt_created,
            'platform_reversal_amount' => (int) $refund->platform_reversal_amount,
            'reason' => (string) $refund->reason,
            'status' => (string) $refund->status,
            'reader_transaction_id' => $refund->reader_transaction_id ? (int) $refund->reader_transaction_id : null,
            'creator_transaction_id' => $refund->creator_transaction_id ? (int) $refund->creator_transaction_id : null,
            'is_idempotent_replay' => $isIdempotentReplay,
            'created_at' => $refund->created_at?->toISOString(),
        ];
    }
}
