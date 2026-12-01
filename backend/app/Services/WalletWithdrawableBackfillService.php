<?php

namespace App\Services;

use App\Models\CoinTransaction;
use App\Models\ComicPurchase;
use App\Models\ComicRefund;
use App\Models\ComicRevenueDistribution;
use App\Models\CreatorDebtLedger;
use App\Models\CreatorWithdrawableLedger;
use App\Models\Wallet;
use Illuminate\Support\Facades\DB;

class WalletWithdrawableBackfillService
{
    public const CREDIT_TYPES = [
        'welcome_bonus',
        'faucet',
        'bank_transfer_topup',
        'top_up',
        'creator_revenue',
        'refund',
        'withdrawal_refund',
    ];

    public const DEBIT_TYPES = [
        'comic_purchase',
        'chapter_unlock',
        'creator_clawback',
        'withdrawal_hold',
    ];

    /**
     * Run withdrawable balance backfill (or dry-run simulation) across wallets in batches.
     *
     * @return array<string, mixed>
     */
    public function run(
        bool $dryRun = false,
        int $chunkSize = 100,
        ?int $walletId = null,
        ?int $userId = null
    ): array {
        $chunkSize = max(1, $chunkSize);

        $report = [
            'dry_run' => $dryRun,
            'chunk_size' => $chunkSize,
            'total_scanned' => 0,
            'skipped_already_backfilled' => 0,
            'clean_wallets_count' => 0,
            'flagged_wallets_count' => 0,
            'total_wallet_balance' => 0,
            'total_predicted_withdrawable' => 0,
            'invariant_violations' => 0,
            'flagged_wallets' => [],
        ];

        $query = Wallet::query()->orderBy('id', 'asc');
        if ($walletId !== null) {
            $query->where('id', $walletId);
        }
        if ($userId !== null) {
            $query->where('user_id', $userId);
        }

        $query->chunkById($chunkSize, function ($wallets) use ($dryRun, &$report) {
            foreach ($wallets as $wallet) {
                $report['total_scanned']++;

                if ($dryRun) {
                    $this->processDryRunWallet($wallet, $report);
                } else {
                    $this->processLiveWallet($wallet->id, $report);
                }
            }
        });

        return $report;
    }

    /**
     * Analyze a single wallet in read-only mode without mutating the database.
     *
     * @return array<string, mixed>
     */
    public function analyzeWallet(Wallet $wallet): array
    {
        $marker = $this->backfillMarker($wallet->id);
        $alreadyBackfilled = CreatorWithdrawableLedger::where('unique_marker', $marker)->exists();

        if ($alreadyBackfilled) {
            return [
                'status' => 'already_backfilled',
                'wallet_id' => (int) $wallet->id,
                'user_id' => (int) $wallet->user_id,
                'balance' => (int) $wallet->balance,
                'debt_balance' => (int) ($wallet->debt_balance ?? 0),
                'predicted_withdrawable' => (int) $wallet->withdrawable_balance,
                'needs_reconciliation' => (bool) $wallet->needs_withdrawal_reconciliation,
                'reason_code' => null,
                'reason_detail' => null,
                'tx_count' => 0,
                'metadata' => [],
            ];
        }

        $userId = (int) $wallet->user_id;
        $walletBalance = (int) $wallet->balance;
        $walletDebt = (int) ($wallet->debt_balance ?? 0);

        $transactions = CoinTransaction::where('user_id', $userId)
            ->orderBy('id', 'asc')
            ->get();

        $distributions = ComicRevenueDistribution::where('creator_id', $userId)
            ->orderBy('id', 'asc')
            ->get(['id', 'purchase_id', 'creator_amount', 'creator_transaction_id', 'status']);

        $debtLedgers = CreatorDebtLedger::where('creator_id', $userId)
            ->orderBy('id', 'asc')
            ->get(['id', 'refund_id', 'type', 'amount']);

        $creatorRefunds = ComicRefund::where('creator_id', $userId)
            ->orderBy('id', 'asc')
            ->get(['id', 'purchase_id', 'creator_clawback_amount', 'creator_transaction_id']);

        // 1. Check empty transaction history
        if ($transactions->isEmpty()) {
            if ($walletBalance > 0 || $walletDebt > 0 || $distributions->isNotEmpty() || $debtLedgers->isNotEmpty() || $creatorRefunds->isNotEmpty()) {
                return $this->flaggedResult(
                    $wallet,
                    'MISSING_TRANSACTION_HISTORY',
                    'Ví có số dư, công nợ hoặc lịch sử doanh thu/hoàn tiền nhưng không có bản ghi coin_transactions.',
                    0
                );
            }

            return $this->cleanResult($wallet, 0, 0, [
                'tx_count' => 0,
                'empty_wallet' => true,
            ]);
        }

        // 2. Verify wallet_id ownership and sequential balance_before / balance_after chain
        $expectedBalance = 0;
        foreach ($transactions as $index => $tx) {
            if ((int) $tx->wallet_id !== (int) $wallet->id) {
                return $this->flaggedResult(
                    $wallet,
                    'WALLET_ID_MISMATCH',
                    "Giao dịch #{$tx->id} gắn wallet_id={$tx->wallet_id} không khớp với wallet_id={$wallet->id}.",
                    $transactions->count()
                );
            }

            $before = (int) $tx->balance_before;
            $after = (int) $tx->balance_after;
            $amount = (int) $tx->amount;

            if ($index === 0 && $before !== 0) {
                return $this->flaggedResult(
                    $wallet,
                    'INVALID_INITIAL_BALANCE',
                    "Giao dịch đầu tiên #{$tx->id} có balance_before={$before} khác 0.",
                    $transactions->count()
                );
            }

            if ($before !== $expectedBalance) {
                return $this->flaggedResult(
                    $wallet,
                    'CHAIN_INTEGRITY_MISMATCH',
                    "Đứt chuỗi số dư tại giao dịch #{$tx->id} ({$tx->type}): balance_before={$before}, kỳ vọng={$expectedBalance}.",
                    $transactions->count()
                );
            }

            if (in_array($tx->type, self::CREDIT_TYPES, true)) {
                $expectedAfter = $before + $amount;
            } elseif (in_array($tx->type, self::DEBIT_TYPES, true)) {
                $expectedAfter = $before - $amount;
            } else {
                return $this->flaggedResult(
                    $wallet,
                    'UNKNOWN_TRANSACTION_TYPE',
                    "Loại giao dịch không xác định '{$tx->type}' tại giao dịch #{$tx->id}.",
                    $transactions->count()
                );
            }

            if ($expectedAfter < 0 || $after !== $expectedAfter) {
                return $this->flaggedResult(
                    $wallet,
                    'CHAIN_INTEGRITY_MISMATCH',
                    "Sai lệch balance_after tại giao dịch #{$tx->id} ({$tx->type}): balance_after={$after}, kỳ vọng={$expectedAfter}.",
                    $transactions->count()
                );
            }

            $expectedBalance = $after;
        }

        if ($expectedBalance !== $walletBalance) {
            return $this->flaggedResult(
                $wallet,
                'FINAL_BALANCE_MISMATCH',
                "Số dư cuối chuỗi giao dịch ({$expectedBalance}) không khớp wallets.balance ({$walletBalance}).",
                $transactions->count()
            );
        }

        // 3. Cross-table reconciliation (Revenue, Debt, Clawback & 1-1 links)
        $creatorRevenueTxs = $transactions->where('type', 'creator_revenue')->values();
        $creatorClawbackTxs = $transactions->where('type', 'creator_clawback')->values();

        $distTxIds = $distributions->pluck('creator_transaction_id')->filter()->map(fn ($id) => (int) $id)->sort()->values()->all();
        $revTxIds = $creatorRevenueTxs->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();

        if ($distributions->contains(fn ($d) => $d->creator_transaction_id === null) || $distTxIds !== $revTxIds) {
            return $this->flaggedResult(
                $wallet,
                'ORPHAN_REVENUE_LINK',
                'Không khớp liên kết 1-1 giữa comic_revenue_distributions.creator_transaction_id và coin_transactions(creator_revenue).',
                $transactions->count()
            );
        }

        $grossDistSum = (int) $distributions->sum('creator_amount');
        $debtRecoveredSum = (int) $debtLedgers->where('type', 'debt_recovered')->sum('amount');
        $debtIncurredSum = (int) $debtLedgers->where('type', 'debt_incurred')->sum('amount');
        $revenueTxSum = (int) $creatorRevenueTxs->sum('amount');

        if ($revenueTxSum !== ($grossDistSum - $debtRecoveredSum)) {
            return $this->flaggedResult(
                $wallet,
                'REVENUE_DISTRIBUTION_MISMATCH',
                "Lệch đối soát doanh thu: SUM(creator_revenue)={$revenueTxSum} khác G_dist({$grossDistSum}) - D_rec({$debtRecoveredSum}).",
                $transactions->count()
            );
        }

        $refundsWithClawback = $creatorRefunds->filter(fn ($r) => (int) $r->creator_clawback_amount > 0)->values();
        $refundClawbackTxIds = $refundsWithClawback->pluck('creator_transaction_id')->filter()->map(fn ($id) => (int) $id)->sort()->values()->all();
        $clawbackTxIds = $creatorClawbackTxs->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();

        if ($refundsWithClawback->contains(fn ($r) => $r->creator_transaction_id === null) || $refundClawbackTxIds !== $clawbackTxIds) {
            return $this->flaggedResult(
                $wallet,
                'ORPHAN_CLAWBACK_LINK',
                'Không khớp liên kết 1-1 giữa comic_refunds.creator_transaction_id và coin_transactions(creator_clawback).',
                $transactions->count()
            );
        }

        $clawbackRefundSum = (int) $creatorRefunds->sum('creator_clawback_amount');
        $clawbackTxSum = (int) $creatorClawbackTxs->sum('amount');
        if ($clawbackTxSum !== $clawbackRefundSum) {
            return $this->flaggedResult(
                $wallet,
                'CLAWBACK_MISMATCH',
                "Lệch đối soát thu hồi: SUM(creator_clawback)={$clawbackTxSum} khác SUM(comic_refunds.creator_clawback_amount)={$clawbackRefundSum}.",
                $transactions->count()
            );
        }

        if (($debtIncurredSum - $debtRecoveredSum) !== $walletDebt) {
            return $this->flaggedResult(
                $wallet,
                'DEBT_BALANCE_MISMATCH',
                "Lệch công nợ: D_incurred({$debtIncurredSum}) - D_recovered({$debtRecoveredSum}) khác wallets.debt_balance({$walletDebt}).",
                $transactions->count()
            );
        }

        // 4. Sequential FIFO replay in memory to compute withdrawable_balance
        $simBalance = 0;
        $simWithdrawable = 0;
        $spendingByTxId = [];
        $purchaseTxQueue = [];

        foreach ($transactions as $tx) {
            $txId = (int) $tx->id;
            $amount = (int) $tx->amount;

            switch ($tx->type) {
                case 'welcome_bonus':
                case 'faucet':
                case 'bank_transfer_topup':
                case 'top_up':
                    $simBalance += $amount;
                    break;

                case 'creator_revenue':
                    $simBalance += $amount;
                    $simWithdrawable += $amount;
                    break;

                case 'comic_purchase':
                case 'chapter_unlock':
                    $nonWithdrawable = $simBalance - $simWithdrawable;
                    $withdrawableDebit = max(0, $amount - $nonWithdrawable);
                    $simBalance -= $amount;
                    $simWithdrawable -= $withdrawableDebit;

                    $spendingByTxId[$txId] = [
                        'tx_id' => $txId,
                        'amount' => $amount,
                        'remaining_restorable' => $withdrawableDebit,
                        'refunded_amount' => 0,
                    ];

                    if ($tx->type === 'comic_purchase' && $tx->reference_type === ComicPurchase::class && $tx->reference_id) {
                        $purchaseTxQueue[(int) $tx->reference_id][] = $txId;
                    }
                    break;

                case 'creator_clawback':
                    $withdrawableDebit = min($simWithdrawable, $amount);
                    $simBalance -= $amount;
                    $simWithdrawable -= $withdrawableDebit;
                    break;

                case 'refund':
                    $matchedOrigTxId = null;

                    if ($tx->refund_for_transaction_id !== null) {
                        $candidateId = (int) $tx->refund_for_transaction_id;
                        if (
                            isset($spendingByTxId[$candidateId])
                            && $candidateId < $txId
                            && ($spendingByTxId[$candidateId]['refunded_amount'] + $amount) <= $spendingByTxId[$candidateId]['amount']
                        ) {
                            $matchedOrigTxId = $candidateId;
                        }
                    } elseif ($tx->reference_type === ComicPurchase::class && $tx->reference_id) {
                        $queue = $purchaseTxQueue[(int) $tx->reference_id] ?? [];
                        foreach ($queue as $candidateId) {
                            if (
                                $candidateId < $txId
                                && $spendingByTxId[$candidateId]['refunded_amount'] === 0
                                && $spendingByTxId[$candidateId]['amount'] === $amount
                            ) {
                                $matchedOrigTxId = $candidateId;
                                break;
                            }
                        }
                    }

                    if ($matchedOrigTxId === null) {
                        return $this->flaggedResult(
                            $wallet,
                            'REFUND_MISSING_ORIGINAL_TRANSACTION',
                            "Giao dịch hoàn tiền #{$txId} không xác định được chính xác giao dịch mua gốc để truy xuất nguồn Coin.",
                            $transactions->count()
                        );
                    }

                    $restore = min($amount, $spendingByTxId[$matchedOrigTxId]['remaining_restorable']);
                    $spendingByTxId[$matchedOrigTxId]['remaining_restorable'] -= $restore;
                    $spendingByTxId[$matchedOrigTxId]['refunded_amount'] += $amount;

                    $simBalance += $amount;
                    $simWithdrawable += $restore;
                    break;

                case 'withdrawal_hold':
                    if ($amount > $simWithdrawable) {
                        return $this->flaggedResult(
                            $wallet,
                            'WITHDRAWAL_HOLD_EXCEEDS_WITHDRAWABLE',
                            "Giao dịch giữ chỗ #{$txId} vượt quá số dư khả dụng rút tại thời điểm phát sinh.",
                            $transactions->count()
                        );
                    }
                    $simBalance -= $amount;
                    $simWithdrawable -= $amount;
                    break;

                case 'withdrawal_refund':
                    $simBalance += $amount;
                    $simWithdrawable += $amount;
                    break;
            }
        }

        if ($simBalance !== $walletBalance || $simWithdrawable < 0 || $simWithdrawable > $walletBalance) {
            return $this->flaggedResult(
                $wallet,
                'REPLAY_INVARIANT_MISMATCH',
                "Vi phạm bất biến sau mô phỏng: simBalance={$simBalance}, walletBalance={$walletBalance}, simWithdrawable={$simWithdrawable}.",
                $transactions->count()
            );
        }

        if ($walletDebt > 0 && $simWithdrawable > 0) {
            return $this->flaggedResult(
                $wallet,
                'DEBT_WITH_POSITIVE_WITHDRAWABLE',
                "Ví đang có nợ ({$walletDebt} Coin) nhưng vẫn phát sinh số dư rút dương ({$simWithdrawable} Coin).",
                $transactions->count()
            );
        }

        return $this->cleanResult($wallet, $simWithdrawable, $transactions->count(), [
            'tx_count' => $transactions->count(),
            'gross_creator_revenue' => $grossDistSum,
            'debt_recovered' => $debtRecoveredSum,
            'net_creator_revenue_tx' => $revenueTxSum,
            'clawback_amount' => $clawbackTxSum,
        ]);
    }

    /**
     * Process dry-run accounting for one wallet.
     */
    protected function processDryRunWallet(Wallet $wallet, array &$report): void
    {
        $result = $this->analyzeWallet($wallet);
        $report['total_wallet_balance'] += (int) $wallet->balance;

        if ($result['status'] === 'already_backfilled') {
            $report['skipped_already_backfilled']++;
            $report['total_predicted_withdrawable'] += (int) $wallet->withdrawable_balance;
            return;
        }

        if ($result['needs_reconciliation']) {
            $report['flagged_wallets_count']++;
            $report['flagged_wallets'][] = [
                'wallet_id' => $result['wallet_id'],
                'user_id' => $result['user_id'],
                'balance' => $result['balance'],
                'debt_balance' => $result['debt_balance'],
                'reason_code' => $result['reason_code'],
                'reason_detail' => $result['reason_detail'],
            ];
            return;
        }

        $predicted = (int) $result['predicted_withdrawable'];
        if ($predicted < 0 || $predicted > (int) $wallet->balance) {
            $report['invariant_violations']++;
        }
        $report['clean_wallets_count']++;
        $report['total_predicted_withdrawable'] += $predicted;
    }

    /**
     * Process live backfill inside a row-locked database transaction.
     */
    protected function processLiveWallet(int $walletId, array &$report): void
    {
        DB::transaction(function () use ($walletId, &$report) {
            $lockedWallet = Wallet::where('id', $walletId)->lockForUpdate()->first();
            if (! $lockedWallet) {
                return;
            }

            $report['total_wallet_balance'] += (int) $lockedWallet->balance;

            $marker = $this->backfillMarker($lockedWallet->id);
            if (CreatorWithdrawableLedger::where('unique_marker', $marker)->lockForUpdate()->exists()) {
                $report['skipped_already_backfilled']++;
                $report['total_predicted_withdrawable'] += (int) $lockedWallet->withdrawable_balance;
                return;
            }

            $result = $this->analyzeWallet($lockedWallet);

            if ($result['needs_reconciliation']) {
                $lockedWallet->withdrawable_balance = 0;
                $lockedWallet->needs_withdrawal_reconciliation = true;
                $lockedWallet->reconciliation_reason = "[{$result['reason_code']}] {$result['reason_detail']}";
                $lockedWallet->save();

                CreatorWithdrawableLedger::create([
                    'wallet_id' => $lockedWallet->id,
                    'user_id' => $lockedWallet->user_id,
                    'coin_transaction_id' => null,
                    'type' => CreatorWithdrawableLedger::TYPE_BACKFILL_INITIAL,
                    'amount' => 0,
                    'withdrawable_before' => 0,
                    'withdrawable_after' => 0,
                    'unique_marker' => $marker,
                    'metadata' => [
                        'status' => 'flagged_for_manual_reconciliation',
                        'reason_code' => $result['reason_code'],
                        'reason_detail' => $result['reason_detail'],
                        'wallet_balance_snapshot' => (int) $lockedWallet->balance,
                        'debt_balance_snapshot' => (int) ($lockedWallet->debt_balance ?? 0),
                    ],
                    'description' => "Backfill tạm khóa đối soát thủ công: {$result['reason_code']}",
                    'created_at' => now(),
                ]);

                $report['flagged_wallets_count']++;
                $report['flagged_wallets'][] = [
                    'wallet_id' => $result['wallet_id'],
                    'user_id' => $result['user_id'],
                    'balance' => $result['balance'],
                    'debt_balance' => $result['debt_balance'],
                    'reason_code' => $result['reason_code'],
                    'reason_detail' => $result['reason_detail'],
                ];
                return;
            }

            $withdrawable = (int) $result['predicted_withdrawable'];
            if ($withdrawable < 0 || $withdrawable > (int) $lockedWallet->balance) {
                $report['invariant_violations']++;
                throw new \LogicException("Backfill invariant violated for wallet #{$lockedWallet->id}");
            }

            $lockedWallet->withdrawable_balance = $withdrawable;
            $lockedWallet->needs_withdrawal_reconciliation = false;
            $lockedWallet->reconciliation_reason = null;
            $lockedWallet->save();

            CreatorWithdrawableLedger::create([
                'wallet_id' => $lockedWallet->id,
                'user_id' => $lockedWallet->user_id,
                'coin_transaction_id' => null,
                'type' => CreatorWithdrawableLedger::TYPE_BACKFILL_INITIAL,
                'amount' => $withdrawable,
                'withdrawable_before' => 0,
                'withdrawable_after' => $withdrawable,
                'unique_marker' => $marker,
                'metadata' => array_merge($result['metadata'], [
                    'status' => 'reconciled_clean',
                    'wallet_balance_snapshot' => (int) $lockedWallet->balance,
                    'debt_balance_snapshot' => (int) ($lockedWallet->debt_balance ?? 0),
                ]),
                'description' => "Khởi tạo đối soát doanh thu rút hợp lệ từ lịch sử ({$result['tx_count']} giao dịch)",
                'created_at' => now(),
            ]);

            $report['clean_wallets_count']++;
            $report['total_predicted_withdrawable'] += $withdrawable;
        });
    }

    protected function backfillMarker(int $walletId): string
    {
        return 'backfill_wallet_' . $walletId;
    }

    /**
     * @return array<string, mixed>
     */
    protected function cleanResult(Wallet $wallet, int $predictedWithdrawable, int $txCount, array $metadata = []): array
    {
        return [
            'status' => 'clean',
            'wallet_id' => (int) $wallet->id,
            'user_id' => (int) $wallet->user_id,
            'balance' => (int) $wallet->balance,
            'debt_balance' => (int) ($wallet->debt_balance ?? 0),
            'predicted_withdrawable' => $predictedWithdrawable,
            'needs_reconciliation' => false,
            'reason_code' => null,
            'reason_detail' => null,
            'tx_count' => $txCount,
            'metadata' => $metadata,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function flaggedResult(Wallet $wallet, string $reasonCode, string $reasonDetail, int $txCount): array
    {
        return [
            'status' => 'flagged',
            'wallet_id' => (int) $wallet->id,
            'user_id' => (int) $wallet->user_id,
            'balance' => (int) $wallet->balance,
            'debt_balance' => (int) ($wallet->debt_balance ?? 0),
            'predicted_withdrawable' => 0,
            'needs_reconciliation' => true,
            'reason_code' => $reasonCode,
            'reason_detail' => $reasonDetail,
            'tx_count' => $txCount,
            'metadata' => [],
        ];
    }
}
